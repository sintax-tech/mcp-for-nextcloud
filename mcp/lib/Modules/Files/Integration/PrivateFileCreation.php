<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Mcp\Confirmation\PrivateCreationBoundary;
use OCA\Mcp\Modules\Files\Deletion\Sharing\DeleteShareAdmission;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\ExclusiveLocking;
use OCP\Files\Folder;
use OCP\Files\IHomeStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/** Verifies the native home and its outgoing and inherited shares with the target parent pinned. */
final class PrivateFileCreation implements PrivateCreationBoundary {
	/**
	 * @param ActorRoot $roots actor-bound Nextcloud root
	 * @param DeleteShareAdmission $shares complete native ancestry and sharing inspection
	 * @param IConfig $config native locking configuration
	 * @param ILockingProvider $locks native lock provider
	 */
	public function __construct(
		private ActorRoot $roots,
		private DeleteShareAdmission $shares,
		private IConfig $config,
		private ILockingProvider $locks,
	) {}

	/** {@inheritDoc} */
	public function run(string $actor, string $path, callable $effect): ?array {
		$parent = null;
		$locked = false;
		try {
			try {
				$root = $this->roots->get($actor);
				$relative = ltrim(dirname($path), '/');
				$parent = $relative === '' ? $root : $root->get($relative);
				if (!$parent instanceof Folder || $parent->getPath() !== $root->getPath() . '/' . $relative
					|| !ExclusiveLocking::available($this->config, $this->locks, $parent->getStorage())) {
					return null;
				}
				$parent->lock(ILockingProvider::LOCK_SHARED);
				$locked = true;
				$current = $root->get($relative);
				if (!$current instanceof Folder || $current->getId() !== $parent->getId()
					|| !$this->physicallyPrivate($root, $current, $relative, basename($path))
					|| $this->shares->source($root, $actor, $current)) {
					return null;
				}
			} catch (\Throwable) {
				return null;
			}
			return $effect();
		} finally {
			if ($locked) {
				try {
					$parent->unlock(ILockingProvider::LOCK_SHARED);
				} catch (\Throwable) {
					// A native unlock failure cannot replace the write result.
				}
			}
		}
	}

	/**
	 * Local home paths must resolve to the same literal path under the user's home.
	 * An existing entry, including a dangling symlink outside the native Files cache, needs confirmation.
	 *
	 * @param Folder $root actor's root
	 * @param Folder $parent resolved parent
	 * @param string $relative expected parent path relative to the root
	 * @param string $name requested basename
	 * @return bool evidence of a private local location with a free name
	 */
	private function physicallyPrivate(Folder $root, Folder $parent, string $relative, string $name): bool {
		$storage = $parent->getStorage();
		if (!$storage->instanceOfStorage(IHomeStorage::class) || !$storage->instanceOfStorage('OC\\Files\\Storage\\Local')
			|| $storage->getId() !== $root->getStorage()->getId()) {
			return false;
		}
		$home = $root->getStorage()->getLocalFile((string)$root->getInternalPath());
		$directory = $storage->getLocalFile((string)$parent->getInternalPath());
		clearstatcache(true);
		if (!is_string($home) || !is_string($directory) || is_link($home) || ($home = realpath($home)) === false
			|| realpath($directory) !== $home . '/' . $relative) {
			return false;
		}
		// realpath alone can miss a symlink that resolves to the same path through another alias.
		$ancestor = $home;
		foreach (explode('/', $relative) as $segment) {
			$ancestor .= '/' . $segment;
			if (is_link($ancestor)) {
				return false;
			}
		}
		$target = $ancestor . '/' . $name;
		return !is_link($target) && !file_exists($target) && !$parent->nodeExists($name);
	}
}
