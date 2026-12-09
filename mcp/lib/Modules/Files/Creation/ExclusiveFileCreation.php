<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Writing\FileWriteBoundary;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use RuntimeException;
use Throwable;

/**
 * A new file created under the server's own file locking, the way the WebDAV PUT of Nextcloud 34 and 35 writes
 * (apps/dav/lib/Connector/Sabre/File.php::put()), so it holds on every storage backend: Local, object storage (S3),
 * Team Folders, shares, external storage and the encryption wrapper.
 *
 * Sequence, all of it inside the locks:
 * 1. a shared lock on the target path, then the folder and its parents shared (View::lockFile() order);
 * 2. the name is checked free on the node view, the storage and the cache; the pre-hooks run (a listener may veto);
 * 3. the target lock becomes exclusive and the name is checked free again;
 * 4. the bytes go to storage->fopen('w'), the cache is updated, the lock goes back to shared;
 * 5. the node read back must be the one just created (same id, same size), visible; the post-hooks run;
 * 6. every lock is released.
 *
 * Every native writer (WebDAV, sync clients, the Files app, other apps through the View) takes the same locks, so
 * while the shared lock is held none of them can create or write the name: an empty file created by somebody else
 * is never adopted and an existing file is never written over. The other writer is refused with a lock error, or
 * refuses us; nothing is merged. A failure after the file opened leaves it in place and names it; nothing is deleted
 * or retried.
 *
 * When the administrator has turned server locking off, FileCreationWriter uses the node API path instead.
 */
final class ExclusiveFileCreation {
	/**
	 * @param ILockingProvider $locking the server's file locking provider, the one the View and WebDAV use
	 * @param IConfig $config system configuration, read for `filelocking.enabled`
	 * @param NativeFileHooks $hooks the file hooks the WebDAV PUT emits around a direct storage write
	 */
	public function __construct(
		private ILockingProvider $locking,
		private IConfig $config,
		private NativeFileHooks $hooks,
	) {
	}

	/** @return bool whether the Nextcloud transactional file locking setting is enabled */
	public function enabled(): bool {
		return $this->config->getSystemValueBool('filelocking.enabled', true);
	}

	/**
	 * @param Folder $folder Resolved destination folder.
	 * @param string $name Validated basename.
	 * @param string|resource $content Bytes to write ('' creates an empty file).
	 * @param FilesAccessGuard $visibilityGuard Visibility gate.
	 * @param ?FileTypeGuard $fileTypes Type policy re-checked before opening and before writing bytes.
	 * @param callable(Throwable): Throwable $onOpenFailure Reconciler when fopen() itself throws.
	 * @param callable(Throwable, ?File, ?int): FileCreationFailure $onAfterOpen Failure mapper once a handle opened.
	 * @return File The newly created file.
	 */
	public function create(
		Folder $folder,
		string $name,
		mixed $content,
		FilesAccessGuard $visibilityGuard,
		?FileTypeGuard $fileTypes,
		callable $onOpenFailure,
		callable $onAfterOpen,
	): File {
		FileWriteBoundary::check($fileTypes, $name);
		$storage = $folder->getStorage();
		if (!$this->enabled()
			|| $this->locking instanceof \OC\Lock\NoopLockingProvider
			|| !$storage instanceof ILockingStorage
			|| !$storage->instanceOfStorage(ILockingStorage::class)) {
			throw new ToolFailure(CreationMessages::lockingUnavailable());
		}
		try {
			$folder->verifyPath($name);
		} catch (InvalidPathException) {
			throw new ArgumentValidationException('Invalid argument: path', 'path', CreationMessages::newFileNameRule());
		}
		$base = trim((string)$folder->getInternalPath(), '/');
		$targetInternal = $base === '' ? $name : $base . '/' . $name;
		$expectedSize = NewFileBytes::expectedSize($content);

		$targetLock = null;
		$parentLocked = false;
		$handle = null;
		$openFailed = null;
		$afterOpenFailure = null;
		try {
			$storage->acquireLock($targetInternal, ILockingProvider::LOCK_SHARED, $this->locking);
			$targetLock = ILockingProvider::LOCK_SHARED;
			$folder->lock(ILockingProvider::LOCK_SHARED);
			$parentLocked = true;

			$this->assertTargetFree($folder, $storage, $base, $name, $targetInternal, $visibilityGuard);
			if (!$this->hooks->beforeCreate($folder, $name)) {
				throw new NotPermittedException($targetInternal);
			}
			$storage->changeLock($targetInternal, ILockingProvider::LOCK_EXCLUSIVE, $this->locking);
			$targetLock = ILockingProvider::LOCK_EXCLUSIVE;
			$this->assertTargetFree($folder, $storage, $base, $name, $targetInternal, $visibilityGuard);
			FileWriteBoundary::check($fileTypes, $name);
			$free = $folder->getFreeSpace();
			if (NewFileBytes::quotaExceeded($free, $expectedSize)) {
				throw new NotEnoughSpaceException($targetInternal);
			}

			try {
				$handle = NodeAccess::mutate(static fn () => $storage->fopen($targetInternal, 'w'), $visibilityGuard);
			} catch (Throwable $e) {
				$openFailed = $e;
			}
			if ($openFailed === null && !is_resource($handle)) {
				$openFailed = match (true) {
					(is_int($free) || is_float($free)) && $free >= 0 && (int)$free === 0 => new NotEnoughSpaceException($targetInternal),
					!$folder->isCreatable() => new NotPermittedException($targetInternal),
					default => new RuntimeException('Failed to open new file for writing.'),
				};
			}
			if ($openFailed === null) {
				$now = time();
				$file = null;
				$createdId = null;
				try {
					$writtenBytes = NewFileBytes::write($handle, $content, $folder, $fileTypes, $name);
					$closed = fclose($handle);
					$handle = null;
					if (!$closed) {
						throw new RuntimeException('Failed to close new file stream.');
					}
					$storage->getUpdater()->update($targetInternal, $now);
					$createdId = (int)$storage->getCache($targetInternal)->getId($targetInternal);
					if ($createdId <= 0) {
						throw new RuntimeException('New file missing from cache after write.');
					}
					$storage->getCache($targetInternal)->update($createdId, ['creation_time' => $now]);

					$storage->changeLock($targetInternal, ILockingProvider::LOCK_SHARED, $this->locking);
					$targetLock = ILockingProvider::LOCK_SHARED;

					$file = NodeAccess::requireFile($folder->get($name));
					if ((int)$file->getId() !== $createdId || (int)$file->getSize() !== $writtenBytes) {
						throw new RuntimeException('New file identity or size mismatch after write.');
					}
					$visibilityGuard->assertVisible($file);
					$this->hooks->afterCreate($folder, $file);
					return $file;
				} catch (Throwable $e) {
					if ($e instanceof ToolFailure && $e->getMessage() === CommonMessages::notFound() && $file !== null) {
						throw $e;
					}
					$afterOpenFailure = $this->finalizeAfterFailure($handle, $storage, $folder, $name, $targetInternal, $now, $file, $createdId, $targetLock, $e);
					$handle = null;
				}
			}
		} finally {
			if (is_resource($handle)) {
				try { fclose($handle); } catch (Throwable) {}
			}
			if ($targetLock !== null) {
				try { $storage->releaseLock($targetInternal, $targetLock, $this->locking); } catch (Throwable) {}
			}
			if ($parentLocked) {
				try { $folder->unlock(ILockingProvider::LOCK_SHARED); } catch (Throwable) {}
			}
			$visibilityGuard->clearCache();
		}

		if ($openFailed !== null) {
			throw $onOpenFailure($openFailed);
		}
		throw $onAfterOpen($afterOpenFailure['error'], $afterOpenFailure['file'], $afterOpenFailure['fileId']);
	}

	/** Verifies parent directory and complete absence of the target across node view, storage and cache under lock. */
	private function assertTargetFree(Folder $folder, IStorage $storage, string $base, string $name, string $targetInternal, FilesAccessGuard $visibilityGuard): void {
		if ($base !== '' && !$storage->is_dir($base)) {
			throw new NotFoundException($base);
		}
		if (!$folder->isCreatable()) {
			throw new NotPermittedException($base);
		}
		if ($folder->nodeExists($name)) {
			try {
				$visibilityGuard->assertVisible($folder->get($name));
			} catch (Throwable) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			throw new FileExists(CreationMessages::fileExists());
		}
		if ($storage->file_exists($targetInternal) || (int)$storage->getCache($targetInternal)->getId($targetInternal) > 0) {
			throw new FileExists(CreationMessages::fileExists());
		}
	}

	/**
	 * Closes any open handle, refreshes cache best-effort and captures node/id of the left-behind file without deleting it.
	 *
	 * @param resource|null $handle
	 * @return array{error: Throwable, file: ?File, fileId: ?int}
	 */
	private function finalizeAfterFailure(mixed $handle, IStorage&ILockingStorage $storage, Folder $folder, string $name, string $targetInternal, int $now, ?File $file, ?int $createdId, ?int &$targetLock, Throwable $error): array {
		if (is_resource($handle)) {
			try { fclose($handle); } catch (Throwable) {}
		}
		try { $storage->getUpdater()->update($targetInternal, $now); } catch (Throwable) {}
		if ($targetLock === ILockingProvider::LOCK_EXCLUSIVE) {
			try {
				$storage->changeLock($targetInternal, ILockingProvider::LOCK_SHARED, $this->locking);
				$targetLock = ILockingProvider::LOCK_SHARED;
			} catch (Throwable) {}
		}
		if ($createdId === null) {
			try {
				$id = (int)$storage->getCache($targetInternal)->getId($targetInternal);
				$createdId = $id > 0 ? $id : null;
			} catch (Throwable) {}
		}
		if ($file === null) {
			try {
				$node = $folder->get($name);
				if ($node instanceof File) {
					$file = $node;
					$createdId ??= (int)$node->getId();
				}
			} catch (Throwable) {}
		}
		return ['error' => $error, 'file' => $file, 'fileId' => $createdId];
	}
}
