<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Access\ResourceScope\NativeNotes;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Notes\Locating\NotesFolderResolver;
use OCA\Mcp\Modules\Notes\Locating\NotesRoot;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/** Native folder identities under the configured Notes root, without content reads or Notes auto-creation. */
final class NotesScopeResources implements NativeNotes {
	private NotesRoot $roots;
	/**
	 * @param IRootFolder $files Native user trees.
	 * @param NotesFolderResolver $folders Read-only Notes configuration resolver.
	 * @param VisibilityGuard $visibility Global exclusions annotate candidates, never widen them.
	 */
	public function __construct(private IRootFolder $files, NotesFolderResolver $folders,
		private VisibilityGuard $visibility) {
		$this->roots = new NotesRoot($files, $folders);
	}

	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$root = $this->root($uid, $module);
		return array_values(array_filter($ids, fn (string $id): bool => $this->folder($root, $id) === null));
	}

	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		$root = $this->root($uid, $module);
		if ($parent === null) {
			return ['items' => $root === null ? [] : [$this->describe($uid, $root)], 'parent' => null];
		}
		$folder = $this->folder($root, $parent);
		if ($folder === null) { throw new InvalidArgumentException('Invalid request'); }
		$items = [];
		foreach ($folder->getDirectoryListing() as $child) {
			if ($child instanceof Folder && $child->isReadable() && $this->roots->contains($root, $child)) {
				$items[] = $this->describe($uid, $child);
			}
		}
		return ['items' => $items, 'parent' => $this->describe($uid, $folder)];
	}

	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		$root = $this->root($uid, $module);
		$named = [];
		foreach ($ids as $id) {
			$folder = $this->folder($root, $id);
			if ($folder !== null) { $named[$id] = $this->describe($uid, $folder); }
		}
		return $named;
	}

	/** @param string $uid Native target user. @param string $module Must be Notes. @return Folder|null Existing root. */
	private function root(string $uid, string $module): ?Folder {
		if ($module !== 'notes') { throw new InvalidArgumentException('Invalid scope module'); }
		$node = $this->roots->current($uid);
		return $node instanceof Folder && $node->isReadable() && (new DecimalIdentity())->accepts((string)$node->getId()) ? $node : null;
	}

	/** @param Folder|null $root Current Notes root. @param string $id Canonical folder fileId. @return Folder|null Native folder. */
	private function folder(?Folder $root, string $id): ?Folder {
		if ($root === null || !(new DecimalIdentity())->accepts($id)) { return null; }
		$candidates = (string)$root->getId() === $id ? [$root] : $root->getById((int)$id);
		foreach ($candidates as $node) {
			if ($node instanceof Folder && (string)$node->getId() === $id && $node->isReadable() && $this->roots->contains($root, $node)) {
				return $node;
			}
		}
		return null;
	}

	/** @param string $uid Native actor. @param Folder $folder Reachable Notes folder. @return array{id:string,name:string,path:string,excluded:bool} Metadata only. */
	private function describe(string $uid, Folder $folder): array {
		$path = $this->files->getUserFolder($uid)->getRelativePath($folder->getPath());
		return ['id' => (string)$folder->getId(), 'name' => $folder->getName(), 'path' => $path === '' ? '/' : $path,
			'excluded' => !$this->visibility->isVisible($folder)];
	}
}
