<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Platform\FileAccess\TargetUserFilesContext;
use OCP\Files\Folder;

/**
 * The Files folders of a target user's own tree that a scope may name (contracts B.4, F4). Folders excluded by tag are
 * listed and marked 'excluded': choosing one has no effect, the exclusion wins.
 *
 * The listing is the native one on purpose, with its native side effects, all admin-only and none of them widening
 * access: getUserFolder() creates the home of a user who never signed in, and getDirectoryListing()
 * (View::getDirectoryContent in stable32–35) may create the missing parent folder of a nested mount and scans
 * uncached sub-storages. It also materializes every child of the folder, files included, before the folder filter:
 * there is no width cap yet. A cache-based listing would lose the mounts and diverge from the native view.
 */
final class FilesScopeResources implements ScopeResourceSource {
	/**
	 * @param TargetUserFilesContext $files Target-account native mount context for eager metadata reads.
	 * @param VisibilityGuard $guard Exclusion tags used to annotate the candidates.
	 */
	public function __construct(
		private TargetUserFilesContext $files,
		private VisibilityGuard $guard,
	) {}

	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		return $this->files->read($uid, fn (Folder $root): array =>
			array_values(array_filter($ids, fn (string $id): bool => $this->folder($root, $id) === null)));
	}

	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		return $this->files->read($uid, function (Folder $root) use ($parent): array {
			$folder = $parent === null ? $root : $this->folder($root, $parent);
			if ($folder === null) {
				throw new InvalidArgumentException('Invalid request');
			}
			$items = [];
			foreach ($folder->getDirectoryListing() as $child) {
				if ($child instanceof Folder && $child->isReadable()) {
					$items[] = $this->describe($root, $child);
				}
			}
			return ['items' => $items, 'parent' => $this->describe($root, $folder)];
		});
	}

	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		return $this->files->read($uid, function (Folder $root) use ($ids): array {
			$named = [];
			foreach ($ids as $id) {
				$folder = $this->folder($root, $id);
				if ($folder !== null) {
					$named[$id] = $this->describe($root, $folder);
				}
			}
			return $named;
		});
	}

	/**
	 * @param Folder $root the user's folder
	 * @param string $id canonical decimal id
	 * @return Folder|null the readable folder with this id in the user's tree
	 */
	private function folder(Folder $root, string $id): ?Folder {
		if ((string)$root->getId() === $id) {
			return $root;
		}
		foreach ($root->getById((int)$id) as $node) {
			if ($node instanceof Folder && (string)$node->getId() === $id && $node->isReadable()) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * @param Folder $root the user's folder
	 * @param Folder $folder a folder of that tree
	 * @return array{id:string, name:string, path:string, excluded:bool}
	 */
	private function describe(Folder $root, Folder $folder): array {
		$path = $folder === $root ? '/' : (string)$root->getRelativePath($folder->getPath());
		return [
			'id' => (string)$folder->getId(),
			'name' => $path === '/' ? '/' : $folder->getName(),
			'path' => $path,
			'excluded' => !$this->guard->isVisible($folder),
		];
	}
}
