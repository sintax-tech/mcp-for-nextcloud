<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Filesystem;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
use OCA\Mcp\Platform\FileAccess\ExclusiveLocking;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Runs a native folder move with a check under its exclusive lock, and refuses the moves where that proves nothing.
 *
 * The check travels in an {@see ExclusiveMoveWrapper} placed on one mount for this call only. A mount is an object in
 * the memory of the current request (Nextcloud builds the mounts of each request again), so no other request or process
 * can meet the wrapper. The target path is locked exclusively before the native move, and only the wrapper lets that
 * move pass the lock: one that takes another way is refused by Nextcloud itself. `finally` removes both.
 */
final class ExclusiveFolderMove {
	/** Storage wrapper of a Team folder with advanced permissions: it leaves out the entries the user may not read. */
	private const FILTERED_STORAGE = 'OCA\\GroupFolders\\ACL\\ACLStorageWrapper';

	/** @param IMountManager $mounts mounts of this request @param IConfig $config server settings @param ILockingProvider $locks active lock provider */
	public function __construct(private IMountManager $mounts, private IConfig $config, private ILockingProvider $locks) {
	}

	/**
	 * Whether the whole content of a folder can be listed and is covered by the lock of its path.
	 *
	 * Refused: a mount itself (the native move only renames the mount and never calls a storage), a folder with another
	 * mount inside (its content has its own locks), a storage that filters its listing and one without native locks.
	 *
	 * @param Node $source folder that would move
	 * @return void
	 * @throws FolderMoveRefused when its content could not be proved
	 */
	public function assertProvable(Node $source): void {
		if (!$this->provable($source)) {
			throw FolderMoveRefused::unproved();
		}
	}

	/** @param Node $source folder that would move @return bool whether {@see self::assertProvable()} accepts it */
	public function provable(Node $source): bool {
		$path = Filesystem::normalizePath($source->getPath());
		$mount = $this->mounts->find($path);
		$storage = $mount?->getStorage();
		return MoveWrapperProbe::supports() && $storage !== null && $mount->getInternalPath($path) !== '' && $this->mounts->findIn($path) === []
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
	 * @throws UncertainWriteFailure when Nextcloud reports a move that ignored its own lock on the target
	 */
	public function run(Node $source, string $target, callable $check, callable $move): mixed {
		$this->assertProvable($source);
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
		$wrapper = null;
		$placed = function () use ($source, $from, $to, $mount, $sourceMount, $sourceStorage, &$wrapper): void {
			if ($this->mounts->find($to)?->getStorage() !== $wrapper
				|| $this->mounts->find($from)?->getStorage() !== ($mount === $sourceMount ? $wrapper : $sourceStorage)) {
				throw FolderMoveRefused::unproved();
			}
			$this->assertProvable($source);
		};
		$wrapper = new ExclusiveMoveWrapper($original, $mount === $sourceMount ? null : $sourceStorage, $sourceMount->getInternalPath($from), $internal, $placed, $check(...));
		$original->acquireLock($internal, ILockingProvider::LOCK_EXCLUSIVE, $this->locks);
		try {
			$mount->wrapStorage(static fn (): ExclusiveMoveWrapper => $wrapper);
			if ($mount->getStorage() !== $wrapper) {
				throw FolderMoveRefused::unproved();
			}
			$result = $move();
		} catch (LockedException $locked) {
			throw $wrapper->bypassed() ? FolderMoveRefused::unproved() : $locked;
		} finally {
			$this->remove($mount, $wrapper, $original);
		}
		if (!$wrapper->passed()) {
			throw new UncertainWriteFailure(FolderMoveMessages::unconfirmed());
		}
		return $result;
	}

	/**
	 * Gives the mount its own storage back and releases the target if the native move did not. If something else wrapped
	 * the mount during the move, that wrapper stays and the one below it is already a plain delegate.
	 *
	 * @param IMountPoint $mount mount the wrapper was placed on
	 * @param ExclusiveMoveWrapper $wrapper wrapper of this operation
	 * @param \OCP\Files\Storage\IStorage $original storage the mount had
	 * @return void
	 */
	private function remove(IMountPoint $mount, ExclusiveMoveWrapper $wrapper, \OCP\Files\Storage\IStorage $original): void {
		$wrapper->disarm($this->locks);
		$mount->wrapStorage(static fn (string $path, object $storage): object => $storage === $wrapper ? $original : $storage);
	}
}
