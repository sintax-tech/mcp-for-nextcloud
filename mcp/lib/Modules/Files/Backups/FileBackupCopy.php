<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Backups;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\LockMessages;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Lock\ManuallyLockedException;

/** Creates and verifies the original copy in the current configured destination. */
final class FileBackupCopy {
	/**
	 * @param \OCA\Mcp\Access\Visibility\VisibilityGuard|null $visibilityGuard existing privacy preservation
	 * @param LockAwareWrite|null $locks existing lock-aware mutation gateway
	 * @param \OCA\Mcp\Platform\Backups\BackupLocation|null $location current destination reader
	 */
	public function __construct(private ?\OCA\Mcp\Access\Visibility\VisibilityGuard $visibilityGuard,
		private ?LockAwareWrite $locks, private ?\OCA\Mcp\Platform\Backups\BackupLocation $location) {
	}

	/**
	 * @param Folder $root acting user's personal root
	 * @param File $file original to copy
	 * @param string $path normalized original path
	 * @param string $stamp actor-local timestamp
	 * @param string $userId acting user uid
	 * @param bool $asUser whether the write runs in the actor's session
	 * @param bool $compare whether to compare the bytes here; false leaves it to {@see \OCA\Mcp\Modules\Files\Writing\UnchangedWrite}
	 * @return string copy path, verified unless $compare is false
	 * @throws ToolFailure on any copy, verification or lock failure
	 */
	public function copy(Folder $root, File $file, string $path, string $stamp, bool $asUser, string $userId, bool $compare = true): string {
		// The node the copy was working on when it failed, so a lock refusal names the backup and not the original.
		DownloadPermission::assertAllowed($file);
		$target = $root;
		$copyId = null;
		try {
			$folder = NodeAccess::mutate(fn () => NodeAccess::ensureFolder($root, ($this->location?->current()['folder'] ?? \OCA\Mcp\Platform\Backups\BackupLocation::LEGACY) . dirname($path)), $this->visibilityGuard);
			$target = $folder;
			$base = $file->getName() . '.' . $stamp;
			$name = $base . '.bak';
			for ($i = 2; $folder->nodeExists($name); $i++) {
				$name = $base . '-' . $i . '.bak';
			}
			// Establish privacy while the new backup contains no sensitive bytes.
			$copy = NodeAccess::mutate(function () use ($folder, $name, &$copyId): File {
				return \OCA\Mcp\Platform\FileAccess\DestinationWrite::run(
					$folder, $name, null, fn () => $folder->newFile($name, ''),
					after: static function () use ($folder, $name, &$copyId): void {
						$copyId = (int)$folder->get($name)->getId();
					},
				);
			}, $this->visibilityGuard);
			if ($copyId === null || $copyId <= 0 || $copyId !== (int)$copy->getId()) {
				throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed());
			}
			$target = $copy;
			$this->visibilityGuard?->copyHiddenTags($file, $copy);
			$stream = $file->fopen('rb');
			if (!is_resource($stream)) {
				throw new \RuntimeException('Backup source stream unavailable');
			}
			try {
				// The new copy is checked right before the original goes into it: a WebDAV client may have locked it.
				$put = static fn () => \OCA\Mcp\Platform\FileAccess\DestinationWrite::fillEmpty(
					$folder, $name, $copyId, static fn () => $copy->putContent($stream),
				);
				NodeAccess::mutate(fn () => $this->locks === null ? $put() : $this->locks->run($put, $copy, $userId, null, $asUser), $this->visibilityGuard);
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			$valid = $copy->getSize() === $file->getSize() && (!$compare || hash_equals(FileDigest::sha256($file), FileDigest::sha256($copy)));
		} catch (LockWriteFailure $e) {
			throw self::failure($e->withNote(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed()), $copyId);
		} catch (ManuallyLockedException $e) {
			// A backup folder locked by files_lock is a lock, and stays one: the checkout answers it with 423.
			$failure = $this->locks?->failure($e, $target, $userId) ?? NodeAccess::lockFailure($e);
			throw self::failure(($failure instanceof LockWriteFailure ? $failure : new LockWriteFailure(LockMessages::lockedWithoutDetails()))
				->withNote(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed()), $copyId);
		} catch (\Throwable) {
			$valid = false;
		}
		if (!$valid) {
			throw self::failure(new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed()), $copyId);
		}
		return $root->getRelativePath($copy->getPath()) ?? '';
	}

	/**
	 * @param ToolFailure $refusal why there is no usable copy
	 * @param int|null $copyId the copy file, null when none was made
	 * @return ToolFailure the same answer, marked when an incomplete copy stays in the user's files
	 */
	private static function failure(ToolFailure $refusal, ?int $copyId): ToolFailure {
		return $copyId === null ? $refusal : new UncertainWriteFailure($refusal->getMessage(), 0, $refusal);
	}
}
