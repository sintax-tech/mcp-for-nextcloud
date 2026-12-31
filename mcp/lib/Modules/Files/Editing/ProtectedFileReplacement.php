<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Backups\AfterCopyFailure;
use OCA\Mcp\Modules\Files\Backups\KeptCopy;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Writing\ContentTypeGate;
use OCA\Mcp\Modules\Files\Writing\ContentWritePlan;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\Modules\Files\Writing\UnchangedWrite;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\FileReplacement;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Replaces an existing file for another module with the same guards as files_edit: the pre-write copy of
 * {@see FileBackup} (versioning, updateable, backup folders, ETag, locks, verified copy or the administrator
 * suspension with native versioning on), the current-name type policy, scope and visibility, and confirm_shared.
 *
 * Nothing is ever deleted or retried: a write that fails unexpectedly after the copy is reported as uncertain,
 * naming the copy that keeps the original.
 */
final class ProtectedFileReplacement implements FileReplacement {
	/** Plan keys this port renames or drops; every other key (lock notice, warnings) is passed on. */
	private const PLAN_KEYS = ['action', 'path', 'etag', 'backup', 'access', 'shared', 'requiresSharedConfirmation', 'recoverable', 'consequence', 'message'];

	/**
	 * @param ActorRoot $roots Bound actor roots.
	 * @param FilesAccessGuard $visibility Current scope and exclusion tags.
	 * @param ContentWritePlan $plans Plan fields of files_edit: ETag, backup decision, access, shared, lock notice.
	 * @param SharedWriteGuard $shared Shared-write confirmation at execution.
	 * @param ContentTypeGate $types Current-name type policy, one snapshot per boundary.
	 * @param FileBackup $backup Existing pre-write copy and its preconditions.
	 * @param LockAwareWrite $locks Lock check right before the write.
	 * @param ReplacementReceipt $receipts Read-back of the replaced file and of its copy.
	 * @param UnchangedWrite $writes Write refused when the file changed after it was inspected.
	 * @param LoggerInterface $logger Safe storage diagnostics.
	 */
	public function __construct(
		private ActorRoot $roots,
		private FilesAccessGuard $visibility,
		private ContentWritePlan $plans,
		private SharedWriteGuard $shared,
		private ContentTypeGate $types,
		private FileBackup $backup,
		private LockAwareWrite $locks,
		private ReplacementReceipt $receipts,
		private UnchangedWrite $writes,
		private LoggerInterface $logger,
	) {
	}

	/** {@inheritDoc} */
	public function inspect(string $userId, string $path, ?string $etag): array {
		[$root, $path, $file] = $this->resolve($userId, $path);
		NodeAccess::checkEtag($file, $etag);
		$this->types->assertCurrentName($file);
		if (!$file->isUpdateable()) {
			throw new ToolFailure(CommonMessages::forbidden());
		}
		$this->writes->assertLocking($file);
		$plan = $this->plans->describe($file, $userId, $path, ['action' => 'mail_save_attachment']);
		return [
			'path' => $path,
			'access' => $plan['access'],
			'shared' => $plan['shared'],
			'requiresSharedConfirmation' => $plan['requiresSharedConfirmation'],
			'replaces' => [
				'path' => $path,
				'fileId' => (int)$file->getId(),
				'size' => (int)$file->getSize(),
				'etag' => $plan['etag'],
			],
			'backup' => $plan['backup'],
			'recoverable' => $plan['recoverable'],
			'backupNote' => $plan['consequence'],
		] + array_diff_key($plan, array_flip(self::PLAN_KEYS));
	}

	/** {@inheritDoc} */
	public function replace(string $userId, string $path, string $content, bool $shared, int $fileId, string $etag): array {
		return $this->replaceWith($userId, $path, $shared, $fileId, $etag, null, $content, strlen($content), hash('sha256', $content));
	}

	/**
	 * The replacement bound to the bytes its plan was made over, compared only under the lock of the file.
	 *
	 * @param string $userId Actor UID.
	 * @param string $path Path of the existing file.
	 * @param string $content Unmodified bytes.
	 * @param bool $shared Shared-write confirmation.
	 * @param ExpectedFile $expected The original of the plan.
	 * @return array<string,mixed> Read-back receipt naming the copy or its suspension, or the shared confirmation.
	 * @throws ToolFailure When the file refuses or is not the one of the plan.
	 * @throws PolicyUnavailable When the Files scope cannot be read.
	 */
	public function replacePlanned(string $userId, string $path, #[\SensitiveParameter] string $content, bool $shared, ExpectedFile $expected): array {
		return $this->replaceWith($userId, $path, $shared, $expected->fileId, $expected->etag, null, $content, strlen($content), hash('sha256', $content), $expected);
	}

	/**
	 * The replacement whose bytes are fetched only once the file passed every check before the copy: same id, scope,
	 * visibility, type policy and confirm_shared. The source runs once; when it fails, nothing was copied or written.
	 * After it, the pre-write copy checks the ETag read before the download, so a file changed meanwhile is refused.
	 *
	 * @param string $userId Actor UID.
	 * @param string $path Path of the existing file.
	 * @param callable(): \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment $source the bytes, fetched once; closed here
	 * @param bool $shared Shared-write confirmation.
	 * @param int $fileId File inspected before.
	 * @param string $etag ETag the write must still find.
	 * @return array<string,mixed> Read-back receipt naming the copy or its suspension, or the shared confirmation.
	 * @throws ToolFailure when the file or the source refuses; with a refusing source the file is untouched
	 * @throws PolicyUnavailable When the Files scope cannot be read.
	 */
	public function replaceFrom(string $userId, string $path, callable $source, bool $shared, int $fileId, string $etag): array {
		return $this->replaceWith($userId, $path, $shared, $fileId, $etag, $source, null, 0, '');
	}

	/**
	 * @param string $userId Actor UID.
	 * @param string $path Path of the existing file.
	 * @param bool $shared Shared-write confirmation.
	 * @param int $fileId File inspected before.
	 * @param string $etag ETag the write must still find.
	 * @param (callable(): \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment)|null $source the stream source, null for inline content
	 * @param mixed $content Inline bytes, null with a source.
	 * @param int $size Inline size; the source's own otherwise.
	 * @param string $sha256 Inline SHA-256; the source's own otherwise.
	 * @param ExpectedFile|null $expected The original of the plan; null takes the file as found.
	 * @return array<string,mixed> Read-back receipt or the shared confirmation.
	 */
	private function replaceWith(string $userId, string $path, bool $shared, int $fileId, string $etag, ?callable $source, mixed $content, int $size, string $sha256, ?ExpectedFile $expected = null): array {
		[$root, $path, $file] = $this->resolve($userId, $path);
		if ((int)$file->getId() !== $fileId) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		$this->types->assertCurrentName($file);
		if (($confirmation = $this->shared->guard($file, $userId, $path, $shared)) !== null) {
			return $confirmation;
		}
		if ($source === null) {
			return $this->replaceFound($root, $userId, $path, $file, $etag, $content, $size, $sha256, $expected);
		}
		$download = $source();
		try {
			// The transfer took time: the file is resolved again, with the same id, before the copy checks its ETag.
			[$root, $path, $file] = $this->resolve($userId, $path);
			if ((int)$file->getId() !== $fileId) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$this->types->assertCurrentName($file);
			if (($confirmation = $this->shared->guard($file, $userId, $path, $shared)) !== null) {
				return $confirmation;
			}
			return $this->replaceFound($root, $userId, $path, $file, $etag, $download->stream(), $download->size, $download->sha256);
		} finally {
			$download->close();
		}
	}

	/**
	 * The pre-write copy, the single write and its read-back.
	 *
	 * @param Folder $root Actor root.
	 * @param string $userId Actor UID.
	 * @param string $path Normalized actor-relative path.
	 * @param File $file The visible file, same id as inspected.
	 * @param string $etag ETag the write must still find.
	 * @param string|resource $content The bytes, inline or a rewound stream.
	 * @param int $size How many bytes they are.
	 * @param string $sha256 Their SHA-256.
	 * @param ExpectedFile|null $expected The original of the plan; null takes the file as found.
	 * @return array<string,mixed> Read-back receipt naming the copy or its suspension.
	 */
	private function replaceFound(Folder $root, string $userId, string $path, File $file, string $etag, mixed $content, int $size, string $sha256, ?ExpectedFile $expected = null): array {
		$this->writes->assertLocking($file);
		$previous = ['fileId' => (int)$file->getId(), 'size' => (int)$file->getSize(), 'etag' => (string)$file->getEtag()];
		// The copy takes room too: without enough for both, none is made.
		ReplacementRoom::assert($file, $content, $size, $this->backup->copies($userId) ? ReplacementRoom::copySize($root, $file) : 0);
		$expected ??= NodeAccess::run(static fn (): ExpectedFile => ExpectedFile::current($file));
		// Versioning, updateable, backup folders, ETag and locks, then the copy, compared under the lock, or the authorized suspension.
		$copy = $this->backup->prepare($root, $file, $path, $userId, $etag, compare: false);
		try {
			$this->visibility->assertVisible($file);
			// After the copy and immediately before the write. A refusal here keeps the copy.
			$this->types->assertCurrentName($file);
			$this->backup->assertWritablePath($path);
			// Another write may have taken the room meanwhile.
			ReplacementRoom::assert($file, $content, $size, 0);
		} catch (PolicyUnavailable $e) {
			throw AfterCopyFailure::unavailable($e, $copy);
		} catch (Throwable $e) {
			throw AfterCopyFailure::explain($e, new KeptCopy($root, $copy, $expected), $file, $this->visibility);
		}
		$uncertain = $this->write($root, $file, $userId, $path, $content, $expected, $copy);
		return UncertainWriteFailure::after(fn (): array => $this->receipts->read($root, $userId, $path, $size, $sha256, $previous, $copy, $expected, $uncertain));
	}

	/**
	 * Writes the bytes once. Lock and quota refusals keep their actionable message and name the copy.
	 *
	 * @param Folder $root Actor root.
	 * @param File $file The file being replaced.
	 * @param string $userId Actor UID.
	 * @param string $path Normalized actor-relative path.
	 * @param string|resource $content Unmodified bytes, inline or a rewound stream.
	 * @param ExpectedFile $expected The file the write may replace.
	 * @param string $copy Copy path, or empty for the authorized suspension.
	 * @return bool Whether the write failed unexpectedly, leaving the file in an unknown state.
	 * @throws ToolFailure When a lock, the quota, a change made meanwhile or a now hidden file refuses the write.
	 * @throws PolicyUnavailable When the Files scope cannot be read.
	 */
	private function write(Folder $root, File $file, string $userId, string $path, mixed $content, ExpectedFile $expected, string $copy): bool {
		try {
			NodeAccess::mutate(fn () => $this->locks->run(fn () => $this->writes->put($root, $path, $file, $expected, $content, $copy), $file, $userId, $path), $this->visibility);
			return false;
		} catch (PolicyUnavailable $e) {
			throw AfterCopyFailure::unavailable($e, $copy);
		} catch (ToolFailure|LockedException $e) {
			throw AfterCopyFailure::explain($e, new KeptCopy($root, $copy, $expected), $file, $this->visibility);
		} catch (NotEnoughSpaceException) {
			throw AfterCopyFailure::explain(new ToolFailure(CommonMessages::insufficientQuota()), new KeptCopy($root, $copy, $expected), $file, $this->visibility);
		} catch (Throwable $e) {
			// Only the class: the message of a storage exception may carry the path.
			$this->logger->error('MCP attachment replace write failed: {exception_class} (code {exception_code})', [
				'app' => 'mcp',
				'exception_class' => $e::class,
				'exception_code' => ExceptionDetails::code($e),
			]);
			return true;
		}
	}

	/**
	 * Resolves the existing file under the current scope, outside every backup folder.
	 *
	 * @param string $userId Actor UID.
	 * @param string $path Path as the caller wrote it.
	 * @return array{0: Folder, 1: string, 2: File} Actor root, normalized path and the visible file.
	 * @throws ToolFailure When the path is a backup folder, missing, hidden, unreadable or a folder.
	 * @throws PolicyUnavailable When the Files scope cannot be read.
	 */
	private function resolve(string $userId, string $path): array {
		$this->visibility->clearCache();
		$this->visibility->assertScopeReadable();
		$root = $this->roots->get($userId);
		$path = PathGuard::normalize($path);
		$this->backup->assertWritablePath($path);
		$file = NodeAccess::run(fn (): File => NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibility)));
		return [$root, $path, $file];
	}
}
