<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OC\Files\Filesystem;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Server;

/**
 * Refuses an occupied name inside the native View operation, with its destination lock already held.
 *
 * View.php in NC 35.0.1: rename 722–753, copy 902–928, stream creation 594–606 and
 * string creation / mkdir 1140–1150. NC 34.0.4: rename 723–754, copy 903–929,
 * stream creation 595–607 and string creation / mkdir 1142–1152. These paths
 * retain the shared lock from the signal until they promote it to exclusive
 * before mutating storage. A separate request cannot acquire the exclusive lock
 * during that interval. The native operation owns both the lock and the effects.
 */
final class DestinationWrite {
	/**
	 * @template T
	 * @param callable(): T $write The single native create, copy or move.
	 * @param 'write'|'copy'|'rename' $signal Signal emitted by that operation.
	 * @param ?string $source Absolute source for copy or move.
	 * @param (callable(): ToolFailure)|null $occupied Safe collision failure.
	 * @param (callable(): void)|null $after Records the identity of a newly created file under the View lock.
	 * @return T The native result once the check has run.
	 */
	public static function run(Folder $parent, string $name, ?WriteVisibility $visibility, callable $write,
		string $signal = 'write', ?string $source = null, ?callable $occupied = null, ?callable $after = null): mixed {
		$storage = self::lockingStorage($parent);
		$target = self::hookPath(rtrim($parent->getPath(), '/') . '/' . $name);
		$name = basename($target);
		$from = $source === null ? null : self::hookPath($source);
		$check = Server::get(DestinationWriteCheck::class);
		return $check->during($signal, $target, $from, static function () use ($parent, $storage, $name, $visibility, $occupied): void {
			DestinationAbsence::check($parent, $storage, $name, $visibility, $occupied
				?? static fn (): ToolFailure => new FileNameTaken(Translator::t('A file or folder already exists at this destination.')));
		}, $write, $after);
	}

	/**
	 * @param Folder $parent Destination folder.
	 * @param string $name Exact basename reserved in a previous checked creation.
	 * @param int $id Identity recorded before the creation lock was released.
	 * @param callable(): void $write Native content write.
	 */
	public static function fillEmpty(Folder $parent, string $name, int $id, callable $write): void {
		self::lockingStorage($parent);
		$target = self::hookPath(rtrim($parent->getPath(), '/') . '/' . $name);
		$name = basename($target);
		$check = Server::get(DestinationWriteCheck::class);
		$check->during('write', $target, null, static function () use ($parent, $name, $id): void {
			$file = $parent->get($name);
			if (!$file instanceof File || (int)$file->getId() !== $id || (int)$file->getSize() !== 0 || $file->getContent() !== '') {
				throw new ToolFailure(CommonMessages::conflict());
			}
		}, $write);
	}

	/** @return IStorage The storage checked for support of native transactional locks. */
	private static function lockingStorage(Folder $parent): IStorage {
		$storage = $parent->getStorage();
		if (!ExclusiveLocking::available(Server::get(IConfig::class), Server::get(ILockingProvider::class), $storage)) {
			throw new ToolFailure(Translator::t('This operation requires native file locking on the destination.'));
		}
		return $storage;
	}

	/**
	 * Refuses partial-upload paths, for which the native View may omit the signal.
	 *
	 * @param string $path File or directory path, absolute or relative.
	 */
	public static function assertHookablePath(string $path): void {
		$normalized = Filesystem::normalizePath($path);
		if (pathinfo($normalized, PATHINFO_EXTENSION) === 'part' || str_contains($normalized, '.part/')) {
			throw new ToolFailure(Translator::t('Nextcloud reserves .part paths for incomplete uploads. Choose a different path.'));
		}
	}

	/**
	 * @param string $absolute Path of the native candidate.
	 * @return string Path in the active filesystem, eligible for the View's signals.
	 */
	private static function hookPath(string $absolute): string {
		$absolute = Filesystem::normalizePath($absolute);
		self::assertHookablePath($absolute);
		// A Bearer request may not have asked for the default View before the first mutation.
		Filesystem::getView();
		$root = Filesystem::getRoot();
		if ($root === null || preg_match('#^/[^/]+/files$#D', $root) !== 1
			|| !str_starts_with($absolute, $root . '/')) {
			throw DestinationWriteCheck::unavailable();
		}
		return substr($absolute, strlen($root));
	}
}
