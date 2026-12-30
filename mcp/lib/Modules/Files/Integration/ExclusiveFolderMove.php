<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Filesystem;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
use OCA\Mcp\Platform\FileAccess\ExclusiveLocking;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Runs a native folder move with a check under its exclusive lock, and refuses the moves where that proves nothing.
 *
 * The check travels in an {@see ExclusiveMoveWrapper} placed on one mount for this call only. A mount is an object in
 * the memory of the current request (Nextcloud builds the mounts of each request again), so no other request or process
 * can meet the wrapper. {@see FolderMoveGate} stops the native move before any effect when Nextcloud would resolve
 * either path to another mount, storage or internal path than the ones checked and locked here. The target path is also
 * locked exclusively from before the native move, and only the wrapper answers for that lock. `finally` removes it all.
 */
final class ExclusiveFolderMove {
	/** Storage wrapper of a Team folder with advanced permissions: it leaves out the entries the user may not read. */
	private const FILTERED_STORAGE = 'OCA\\GroupFolders\\ACL\\ACLStorageWrapper';

	/** @param IMountManager $mounts mounts of this request @param IConfig $config server settings @param ILockingProvider $locks active lock provider @param IEventDispatcher $events native events of this request */
	public function __construct(private IMountManager $mounts, private IConfig $config, private ILockingProvider $locks, private IEventDispatcher $events) {
	}

	/**
	 * Whether the whole content of a folder can be listed and is covered by the lock of its path.
	 *
	 * Refused: a mount itself (the native move only renames the mount and never calls a storage), a folder with another
	 * mount inside (its content has its own locks), a storage that filters its listing and one without native locks.
	 *
	 * It reads no folder and must come before any listing: View::getDirectoryContent creates the missing parent of a
	 * mount below the folder it lists. A mount below the destination is refused too, as the folder is listed there again.
	 *
	 * @param Node $source folder that would move
	 * @param string $target absolute destination path
	 * @return bool whether its content could be proved
	 */
	public function provable(Node $source, string $target): bool {
		$path = Filesystem::normalizePath($source->getPath());
		$mount = $this->mounts->find($path);
		$storage = $mount?->getStorage();
		return MoveWrapperProbe::supports() && $storage !== null && $mount->getInternalPath($path) !== '' && $this->mounts->findIn($path) === []
			&& $this->mounts->findIn(Filesystem::normalizePath($target)) === []
			&& !$storage->instanceOfStorage(self::FILTERED_STORAGE)
			&& ExclusiveLocking::available($this->config, $this->locks, $source->getStorage());
	}

	/**
	 * @template T
	 * @param Node $source folder that moves
	 * @param string $target absolute destination path
	 * @param callable(): void $check runs with the source locked exclusively; throws to stop the move
	 * @param callable(): T $move the single native move
	 * @return T what the native move returned
	 * @throws FolderMoveRefused before any change, when the check cannot be placed or the native move does not reach it
	 * @throws LockedException before any change, when another operation uses the target
	 * @throws UncertainWriteFailure when Nextcloud reports a move that never reached the check
	 */
	public function run(Node $source, string $target, callable $check, callable $move): mixed {
		if (!$this->provable($source, $target)) {
			throw FolderMoveRefused::unproved();
		}
		$from = Filesystem::normalizePath($source->getPath());
		$to = Filesystem::normalizePath($target);
		$sourceMount = $this->mounts->find($from);
		$sourceStorage = $sourceMount->getStorage();
		$mount = $this->mounts->find($to);
		$original = $mount?->getStorage();
		// Two mounts on one storage object: wrapping one of them would change which native path View::rename takes.
		if ($original === null || ($mount !== $sourceMount && $original === $sourceStorage)
			|| !ExclusiveLocking::available($this->config, $this->locks, $original)) {
			throw FolderMoveRefused::unproved();
		}
		$internal = $mount->getInternalPath($to);
		$sourceInternal = $sourceMount->getInternalPath($from);
		$wrapper = null;
		$placed = function () use ($source, $from, $to, $mount, $sourceMount, $sourceStorage, $internal, $sourceInternal, &$wrapper): bool {
			return $this->mounts->find($to) === $mount && $mount->getStorage() === $wrapper && $mount->getInternalPath($to) === $internal
				&& $this->mounts->find($from) === $sourceMount && $sourceMount->getStorage() === ($mount === $sourceMount ? $wrapper : $sourceStorage)
				&& $sourceMount->getInternalPath($from) === $sourceInternal && $this->provable($source, $to);
		};
		$gate = new FolderMoveGate($this->events, $from, $to, $placed);
		$wrapper = new ExclusiveMoveWrapper($original, $mount === $sourceMount ? null : $sourceStorage, $sourceInternal, $internal,
			static fn (): bool => $gate->isOpen() && $placed(), $check(...));
		$original->acquireLock($internal, ILockingProvider::LOCK_EXCLUSIVE, $this->locks);
		try {
			$mount->wrapStorage(static fn (): ExclusiveMoveWrapper => $wrapper);
			if ($mount->getStorage() !== $wrapper) {
				throw FolderMoveRefused::unproved();
			}
			$result = $gate->during($move);
		} finally {
			$this->remove($mount, $wrapper, $original, $internal);
		}
		if (!$wrapper->passed()) {
			throw new UncertainWriteFailure(ReorganizationMessages::moveUncertain());
		}
		return $result;
	}

	/**
	 * Gives the mount its own storage back, and then releases the target if the native move did not take its lock over. If
	 * something else wrapped the mount during the move, that wrapper stays and the one below it is already a plain delegate.
	 *
	 * @param IMountPoint $mount mount the wrapper was placed on
	 * @param ExclusiveMoveWrapper $wrapper wrapper of this operation
	 * @param IStorage $original storage the mount had
	 * @param string $internal internal path of the target, locked there
	 * @return void
	 */
	private function remove(IMountPoint $mount, ExclusiveMoveWrapper $wrapper, IStorage $original, string $internal): void {
		$held = $wrapper->disarm();
		try {
			$mount->wrapStorage(static fn (string $path, object $storage): object => $storage === $wrapper ? $original : $storage);
		} finally {
			if ($held) {
				try {
					$original->releaseLock($internal, ILockingProvider::LOCK_EXCLUSIVE, $this->locks);
				} catch (\Throwable) {
					// The outcome of the move stands. Nextcloud releases what this request still holds when it ends.
				}
			}
		}
	}
}
