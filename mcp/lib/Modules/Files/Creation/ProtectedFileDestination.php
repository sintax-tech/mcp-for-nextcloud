<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Platform\FileAccess\{ActorRoot, NewFileDestination, NodeAccessInfo, SharedWriteGuard, NodeAccess, CommonMessages, DownloadPermission};
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Log\LoggerInterface;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCP\Files\NotEnoughSpaceException;
use OCP\Lock\LockedException;
use Throwable;
use RuntimeException;

/** Reuses Files creation and its final policy/lock boundary for other modules. No replacement or deletion. */
final class ProtectedFileDestination implements NewFileDestination {
	/**
	 * @param ActorRoot $roots Bound actor roots.
	 * @param FileCreation $creation Existing creation flow.
	 * @param SharedWriteGuard $shared Shared guard.
	 * @param NodeAccessInfo $access Access metadata.
	 * @param FilesAccessGuard $visibility Current scope and visibility.
	 * @param LoggerInterface $logger Safe storage diagnostics.
	 */
	public function __construct(
		private ActorRoot $roots,
		private FileCreation $creation,
		private SharedWriteGuard $shared,
		private NodeAccessInfo $access,
		private FilesAccessGuard $visibility,
		private LoggerInterface $logger,
	) {
	}

	/** {@inheritDoc} */
	public function inspect(string $userId, string $path): array {
		$this->visibility->clearCache();
		$this->visibility->assertScopeReadable();
		$target = $this->creation->target($this->roots->get($userId), $path);
		FileCreation::assertCreatable($target['folder']);
		$shared = $this->shared->guard($target['folder'], $userId, $target['path'], false);
		return [
			'path' => $target['path'],
			'folderId' => (int)$target['folder']->getId(),
			'access' => $this->access->describe($target['folder'], $userId),
			'shared' => $shared === null ? [] : [$shared],
			'requiresSharedConfirmation' => $shared !== null,
		];
	}

	/** {@inheritDoc} */
	public function create(string $userId, string $path, string $content, bool $shared, int $folderId): array {
		return $this->place($userId, $path, $shared, $folderId, null, $content, strlen($content), hash('sha256', $content));
	}

	/**
	 * A new file whose bytes are fetched only once the destination passed every check: the free name, the same folder,
	 * scope, visibility, creatable folder and confirm_shared. The source runs once; when it fails, nothing is created.
	 * After it, the destination is checked again (another client may have taken the name, the folder may have gone or
	 * become hidden) before the single write, and the receipt compares the bytes read back with the size and SHA-256
	 * of the source.
	 *
	 * @param string $userId Actor UID.
	 * @param string $path Path of the new file.
	 * @param callable(): \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment $source the bytes, fetched once; closed here
	 * @param bool $shared Shared-write confirmation.
	 * @param int $folderId Folder inspected before.
	 * @return array<string,mixed> Read-back receipt, or the shared confirmation without running the source.
	 * @throws ToolFailure when the destination or the source refuses; nothing was created then
	 */
	public function createFrom(string $userId, string $path, callable $source, bool $shared, int $folderId): array {
		return $this->place($userId, $path, $shared, $folderId, $source, null, 0, '');
	}

	/**
	 * @param string $userId Actor UID.
	 * @param string $path Path of the new file.
	 * @param bool $shared Shared-write confirmation.
	 * @param int $folderId Folder inspected before.
	 * @param (callable(): \OCA\Mcp\Modules\Files\Importing\DownloadedAttachment)|null $source the stream source, null for inline content
	 * @param string|null $content Inline bytes, null with a source.
	 * @param int $size Inline size; the source's own otherwise.
	 * @param string $sha256 Inline SHA-256; the source's own otherwise.
	 * @return array<string,mixed> Read-back receipt or the shared confirmation.
	 */
	private function place(string $userId, string $path, bool $shared, int $folderId, ?callable $source, mixed $content, int $size, string $sha256): array {
		$target = $this->admit($userId, $path, $folderId);
		if (($confirmation = $this->shared->guard($target['folder'], $userId, $target['path'], $shared)) !== null) {
			return $confirmation;
		}
		FileCreation::assertCreatable($target['folder']);
		$download = null;
		try {
			if ($source !== null) {
				$download = $source();
				// The transfer took time: the name, the folder, the scope and the shared answer are read again.
				$target = $this->admit($userId, $path, $folderId);
				if (($confirmation = $this->shared->guard($target['folder'], $userId, $target['path'], $shared)) !== null) {
					return $confirmation;
				}
				FileCreation::assertCreatable($target['folder']);
				[$content, $size, $sha256] = [$download->stream(), $download->size, $download->sha256];
			}
			return $this->written($userId, $target, $content, $size, $sha256);
		} finally {
			$download?->close();
		}
	}

	/**
	 * @param string $userId Actor UID.
	 * @param string $path Path of the new file.
	 * @param int $folderId Folder inspected before.
	 * @return array{path:string, name:string, folderPath:string, folder:\OCP\Files\Folder} the free target in the same folder
	 * @throws ToolFailure when the scope, the folder or the name refuses
	 */
	private function admit(string $userId, string $path, int $folderId): array {
		$this->visibility->clearCache();
		$this->visibility->assertScopeReadable();
		$target = $this->creation->target($this->roots->get($userId), $path);
		if ((int)$target['folder']->getId() !== $folderId) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return $target;
	}

	/**
	 * The single write and its read-back.
	 *
	 * @param string $userId Actor UID.
	 * @param array{path:string, name:string, folderPath:string, folder:\OCP\Files\Folder} $target the admitted target
	 * @param string|resource $content the bytes, inline or a rewound stream
	 * @param int $size how many bytes they are
	 * @param string $expected their SHA-256
	 * @return array<string,mixed> the receipt, saved, created without a digest, or uncertain
	 */
	private function written(string $userId, array $target, mixed $content, int $size, string $expected): array {
		// Creation failures may leave an empty or partial node. Never delete it or retry the sink.
		try {
			$written = $this->creation->write($target['folder'], $target['name'], $content, $userId);
		} catch (FileCreationFailure $e) {
			// The file exists, empty or incomplete: the receipt names it, with the reason the write stopped.
			// Without a path the failure could not tell whether the file is visible: the receipt names nothing.
			return ($e->path === null ? [] : ['path' => $target['path']]) + ($e->fileId === null ? [] : ['fileId' => $e->fileId])
				+ ['outcome' => 'uncertain', 'verified' => false, 'message' => $e->getMessage()];
		} catch (ToolFailure|ArgumentValidationException|PolicyUnavailable $e) {
			throw $e;
		} catch (LockedException|NotEnoughSpaceException $e) {
			NodeAccess::run(static fn () => throw $e);
		} catch (Throwable $e) {
			$this->logger->error('MCP attachment save write failed: {exception_class} (code {exception_code})', [
				'app' => 'mcp',
				'exception_class' => $e::class,
				'exception_code' => ExceptionDetails::code($e),
			]);
			return $this->uncertain($target, null);
		}
		$writtenId = null;
		try {
			$writtenId = (int)$written->getId();
			$file = NodeAccess::requireFile($target['folder']->get($target['name']));
			$this->visibility->assertVisible($file);
			$receipt = $this->creation->receipt($target, $file, $userId);
			if (!str_starts_with($file->getPath(), '/' . $userId . '/files/')) {
				throw new RuntimeException();
			}
			$readPath = '/' . ltrim(substr($file->getPath(), strlen('/' . $userId . '/files')), '/');
			if ($readPath !== $target['path']) {
				throw new RuntimeException();
			}
			$receipt['path'] = $readPath;
			$created = $writtenId > 0 && $writtenId === $receipt['fileId']
				&& $receipt['size'] === $size && $receipt['etag'] !== '';
			if (!DownloadPermission::allows($file)) {
				return $created && (int)$file->getId() === $writtenId && (string)$file->getEtag() === $receipt['etag']
					? self::createdWithoutDigest($receipt) : $this->uncertain($target, $writtenId);
			}
			$stream = $file->fopen('r');
			if (!is_resource($stream)) {
				throw new RuntimeException();
			}
			try {
				$hash = hash_init('sha256');
				hash_update_stream($hash, $stream);
				$actual = hash_final($hash);
			} finally {
				fclose($stream);
			}
			$after = NodeAccess::requireFile($target['folder']->get($target['name']));
			$this->visibility->assertVisible($after);
			$stable = $created && (int)$after->getId() === $receipt['fileId']
				&& (int)$after->getSize() === $receipt['size']
				&& (string)$after->getEtag() === $receipt['etag']
				&& (string)$file->getEtag() === $receipt['etag'];
			if (!DownloadPermission::allows($after)) {
				return $stable ? self::createdWithoutDigest($receipt) : $this->uncertain($target, $writtenId);
			}
			$verified = $stable && hash_equals($expected, $actual);
			return $receipt + ['outcome' => $verified ? 'saved' : 'uncertain', 'verified' => $verified, 'sha256' => $actual];
		} catch (Throwable) {
			if ((new NewFileVisibility($this->visibility))->of($target['folder'], $target['name']) === NewFileVisibility::HIDDEN) {
				// The file the actor just wrote is now hidden from MCP: the answer is the opaque one of any hidden item.
				throw new UncertainWriteFailure(CommonMessages::notFound());
			}
			// The file was written: whatever else stops its read-back, an unreadable policy included, leaves it uncertain
			// and named, never a refusal or a 503 that hides it.
			return $this->uncertain($target, $writtenId);
		}
	}

	/**
	 * @param array<string,mixed> $receipt Visible metadata confirming the new file.
	 * @return array<string,mixed> Confirmed creation without content verification.
	 */
	private static function createdWithoutDigest(array $receipt): array {
		return $receipt + ['outcome' => 'created', 'verified' => false, 'message' => CreationMessages::createdWithoutDigest()];
	}

	/**
	 * @param array{path: string, name: string, folder: \OCP\Files\Folder} $target the destination of the write
	 * @param int|null $fileId the id of the file written, null when it is not known
	 * @return array<string, mixed> the uncertain receipt, naming the file only when the rules do not hide it now
	 */
	private function uncertain(array $target, ?int $fileId): array {
		$named = (new NewFileVisibility($this->visibility))->of($target['folder'], $target['name']) !== NewFileVisibility::HIDDEN;
		return ($named ? ['path' => $target['path']] + ($fileId === null ? [] : ['fileId' => $fileId]) : []) + ['outcome' => 'uncertain', 'verified' => false];
	}
}
