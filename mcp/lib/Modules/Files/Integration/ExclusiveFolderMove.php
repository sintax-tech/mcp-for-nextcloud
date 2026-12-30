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

/**
 * Runs a native folder move with a check under its exclusive lock, and refuses the moves where that proves nothing.
 *
 * The check travels in an {@see ExclusiveMoveWrapper} placed on one mount for this call only. A mount is an object in
 * the memory of the current request (Nextcloud builds the mounts of each request again), so no other request or process
 * can meet the wrapper. Inside this request it answers only to the exact paths of the move, and `finally` removes it.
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
		$path = Filesystem::normalizePath($source->getPath());
		$mount = $this->mounts->find($path);
		$storage = $mount?->getStorage();
		if ($storage === null || $mount->getInternalPath($path) === '' || $this->mounts->findIn($path) !== []
			|| $storage->instanceOfStorage(self::FILTERED_STORAGE)
			|| !ExclusiveLocking::available($this->config, $this->locks, $source->getStorage())) {
			throw FolderMoveRefused::unproved();
		}
	}

	/**
	 * @template T
	 * @param Node $source folder that moves
	 * @param string $target absolute destination path
	 * @param callable(): void $check runs with the source locked exclusively; throws to stop the move
	 * @param callable(): T $move the single native move
	 * @return T what the native move returned
	 * @throws FolderMoveRefused before any change, when the check cannot be placed
	 * @throws UncertainWriteFailure when the native move succeeded without reaching the check
	 */
	public function run(Node $source, string $target, callable $check, callable $move): mixed {
		$this->assertProvable($source);
		$from = Filesystem::normalizePath($source->getPath());
		$to = Filesystem::normalizePath($target);
		$sourceMount = $this->mounts->find($from);
		$mount = $this->mounts->find($to);
		$original = $mount?->getStorage();
		// Two mounts on one storage object: wrapping one of them would change which native path View::rename takes.
		if ($original === null || ($mount !== $sourceMount && $original === $sourceMount?->getStorage())) {
			throw FolderMoveRefused::unproved();
		}
		$wrapper = new ExclusiveMoveWrapper($original, $sourceMount->getInternalPath($from), $mount->getInternalPath($to), $check);
		try {
			$mount->wrapStorage(static fn (): ExclusiveMoveWrapper => $wrapper);
			if ($mount->getStorage() !== $wrapper) {
				throw FolderMoveRefused::unproved();
			}
			$result = $move();
		} finally {
			$this->remove($mount, $wrapper, $original);
		}
		if (!$wrapper->passed()) {
			throw new UncertainWriteFailure(FolderMoveMessages::unconfirmed());
		}
		return $result;
	}

	/**
	 * Gives the mount its own storage back. If something else wrapped the mount during the move, that wrapper stays and
	 * the one below it is already a plain delegate.
	 *
	 * @param IMountPoint $mount mount the wrapper was placed on
	 * @param ExclusiveMoveWrapper $wrapper wrapper of this operation
	 * @param \OCP\Files\Storage\IStorage $original storage the mount had
	 * @return void
	 */
	private function remove(IMountPoint $mount, ExclusiveMoveWrapper $wrapper, \OCP\Files\Storage\IStorage $original): void {
		$wrapper->disarm();
		$mount->wrapStorage(static fn (string $path, object $storage): object => $storage === $wrapper ? $original : $storage);
	}
}
