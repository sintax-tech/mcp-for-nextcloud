<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Throwable;

/** Final creation boundary; uses the native exclusive lock when enabled and names any file left behind on failure. */
final class FileCreationWriter {
	/**
	 * @param FilesAccessGuard $visibilityGuard Existing visibility checks.
	 * @param LoggerInterface $logger Safe storage diagnostics.
	 * @param LockAwareWrite $locks Names the files_lock holder of a lock met while writing.
	 * @param FileTypeGuard|null $fileTypes Policy evaluator.
	 * @param ExclusiveFileCreation $exclusive Native-locked exclusive creator.
	 */
	public function __construct(
		private FilesAccessGuard $visibilityGuard,
		private LoggerInterface $logger,
		private LockAwareWrite $locks,
		private ?FileTypeGuard $fileTypes,
		private ExclusiveFileCreation $exclusive,
	) {
	}

	/**
	 * @param Folder $folder Resolved destination folder.
	 * @param string $name Final basename.
	 * @param string|resource $content Bytes to write.
	 * @param string|null $userId Actor whose own view names the file and whose files_lock holder is named.
	 * @param bool $asUser Whether the request acts as the user.
	 * @return File Created node.
	 * @throws ToolFailure If the destination, policy, lock or storage refuses before the file exists.
	 * @throws FileCreationFailure If anything fails after Nextcloud opened the file; it names the file left behind.
	 * @throws ArgumentValidationException If storage refuses the final basename.
	 */
	public function write(Folder $folder, string $name, mixed $content, ?string $userId, bool $asUser): File {
		try {
			$onOpenFailure = fn (Throwable $e): Throwable => $this->reconciled($folder, $name, $userId, self::mapNative($e));
			$onAfterOpen = fn (Throwable $e, ?File $file, ?int $fileId): FileCreationFailure => $this->failedAfterCreation($folder, $name, $file, $fileId, $userId, $e);
			if (!$this->exclusive->enabled()) {
				return (new UnlockedFileCreation($this->visibilityGuard, $this->locks, $this->fileTypes))
					->create($folder, $name, $content, $userId, $asUser, $onOpenFailure, $onAfterOpen);
			}
			return $this->exclusive->create(
				$folder,
				$name,
				$content,
				$this->visibilityGuard,
				$this->fileTypes,
				$onOpenFailure,
				$onAfterOpen,
			);
		} catch (FileCreationFailure|FileExists|ArgumentValidationException|ToolFailure|PolicyUnavailable $e) {
			throw $e;
		} catch (Throwable $e) {
			$mapped = self::mapNative($e);
			if (!$mapped instanceof ToolFailure) {
				$this->logFailure($mapped);
			}
			throw $mapped;
		}
	}

	/**
	 * What a native storage exception means for the agent, through the same mapping every Files write uses
	 * ({@see NodeAccess::run()}): a lock, a full quota, a denied folder become their refusals; anything else is kept.
	 *
	 * @param Throwable $e what the storage or the creator raised
	 * @return Throwable the refusal it stands for, or $e itself
	 */
	private static function mapNative(Throwable $e): Throwable {
		try {
			NodeAccess::run(static fn () => throw $e);
		} catch (Throwable $mapped) {
			return $mapped;
		}
		return $e;
	}

	/**
	 * What a native creation call that threw leaves behind, read again: the name was previously free, so a name still
	 * free means nothing was created and the failure leaves as it always did (a refusal, a 503, the original
	 * exception). A name that now exists is named when the actor may see it ({@see NewFileVisibility}), without an id
	 * that would claim it as ours; when it is hidden or cannot be read, the answer names nothing.
	 *
	 * @param Folder $folder the destination folder
	 * @param string $name the basename the write tried to create
	 * @param string|null $userId the actor, whose own view gives the path
	 * @param Throwable $e what the open threw, already mapped
	 * @return Throwable the original failure, or a FileCreationFailure when a file may have been created
	 */
	private function reconciled(Folder $folder, string $name, ?string $userId, Throwable $e): Throwable {
		if (!$e instanceof ToolFailure) {
			$this->logFailure($e);
		}
		$reason = $e instanceof ToolFailure ? $e : null;
		try {
			if (!$folder->nodeExists($name)) {
				return $e;
			}
		} catch (Throwable) {
			// The name cannot be read again: whatever is there is never named.
		}
		if ((new NewFileVisibility($this->visibilityGuard))->of($folder, $name) !== NewFileVisibility::VISIBLE) {
			return new FileCreationFailure(CreationMessages::createUnconfirmed(self::opaqueReason($e)), null, null, $reason);
		}
		$path = $this->visiblePath($folder, $name, $userId);
		return new FileCreationFailure(CreationMessages::createMayExist($reason?->getMessage(), $path), $path, null, $reason);
	}

	/**
	 * The failure of a step that ran after the storage opened the new file, with the reason it keeps.
	 *
	 * @param Folder $folder the destination folder
	 * @param string $name the basename of the new file
	 * @param File|null $file the new file when it could be read back
	 * @param int|null $fileId its id in the cache, when known
	 * @param string|null $userId the actor
	 * @param Throwable $e what stopped the write: a readable refusal (type policy, storage), a native lock or a full
	 *                     quota, or an unexplained failure (an unreadable policy included), logged by class only
	 * @return FileCreationFailure the reason and the file left behind
	 */
	private function failedAfterCreation(Folder $folder, string $name, ?File $file, ?int $fileId, ?string $userId, Throwable $e): FileCreationFailure {
		$reason = match (true) {
			$e instanceof ToolFailure => $e,
			$e instanceof LockedException => $file !== null && $userId !== null
				? $this->locks->failure($e, $file, $userId)
				: NodeAccess::lockFailure($e),
			$e instanceof NotEnoughSpaceException => new ToolFailure(CommonMessages::insufficientQuota()),
			default => null,
		};
		if ($reason === null) {
			$this->logFailure($e);
		}
		return $this->leftBehind($folder, $name, $file, $fileId, $userId, $reason, $e);
	}

	/**
	 * The failure of a write that stopped after the file was opened, naming the file it left unless the rules hide
	 * it now ({@see NewFileVisibility}). Nothing is deleted or retried.
	 *
	 * @param Folder $folder the destination folder
	 * @param string $name the basename of the new file
	 * @param File|null $file the new file when it could be read back
	 * @param int|null $fileId its id in the cache, when known
	 * @param string|null $userId the actor, whose own view gives the path; null names the file by its basename only
	 * @param ToolFailure|null $reason the refusal that stopped the write; null for an unexplained failure
	 * @param Throwable $cause what stopped the write, whose class alone gives the reason of an opaque answer
	 * @return FileCreationFailure the reason, kept as the previous exception, and the file left behind
	 */
	private function leftBehind(Folder $folder, string $name, ?File $file, ?int $fileId, ?string $userId, ?ToolFailure $reason, Throwable $cause): FileCreationFailure {
		if ((new NewFileVisibility($this->visibilityGuard))->of($folder, $name) === NewFileVisibility::HIDDEN) {
			return new FileCreationFailure(CreationMessages::createUnconfirmed(self::opaqueReason($cause)), null, null, $reason);
		}
		$path = $this->visiblePath($folder, $name, $userId);
		if ($fileId === null && $file !== null) {
			try {
				$fileId = (int)$file->getId();
			} catch (Throwable) {
				// The file is still named by its path; never a second failure on top of the first.
			}
		}
		return new FileCreationFailure(CreationMessages::createLeftBehind($reason?->getMessage(), $path), $path, $fileId, $reason);
	}

	/**
	 * Logs an unexplained failure by class and code only: the message of a storage exception may carry the path.
	 *
	 * @param Throwable $e the failure
	 * @return void
	 */
	private function logFailure(Throwable $e): void {
		$this->logger->error('MCP new file write failed: {exception_class} (code {exception_code})', [
			'app' => 'mcp',
			'exception_class' => $e::class,
			'exception_code' => ExceptionDetails::code($e),
		]);
	}

	/**
	 * @param Folder $folder the destination folder
	 * @param string $name the basename of the file
	 * @param string|null $userId the actor, whose own view gives the path; null names the file by its basename only
	 * @return string the path of the file as the actor sees it, or its basename when that cannot be told
	 */
	private function visiblePath(Folder $folder, string $name, ?string $userId): string {
		try {
			$folderPath = $folder->getPath();
			$prefix = '/' . $userId . '/files';
			if ($userId !== null && ($folderPath === $prefix || str_starts_with($folderPath, $prefix . '/'))) {
				return rtrim(substr($folderPath, strlen($prefix)), '/') . '/' . $name;
			}
		} catch (Throwable) {
			// The basename is all that is known.
		}
		return $name;
	}

	/**
	 * The reason of an answer that names nothing, from the kind of the failure alone: the text of the failure may name
	 * the file (a lock explained with its path, a refusal that quotes it), so it is never published here; the failure
	 * stays the previous exception for its HTTP status.
	 *
	 * @param Throwable $cause what stopped the write
	 * @return string|null a fixed reason for a lock or a full quota; null when the kind tells nothing the user can act on
	 */
	private static function opaqueReason(Throwable $cause): ?string {
		$message = $cause instanceof ToolFailure ? $cause->getMessage() : null;
		return match (true) {
			$cause instanceof LockWriteFailure, $cause instanceof LockedException, $message === CommonMessages::locked() => CommonMessages::locked(),
			$cause instanceof NotEnoughSpaceException, $message === CommonMessages::insufficientQuota() => CommonMessages::insufficientQuota(),
			default => null,
		};
	}
}
