<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Locating;

use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;

/** Read-only native Notes root and ancestry, independent of MCP policy. */
final class NotesRoot {
	/** @param IRootFolder $files Native user trees. @param NotesFolderResolver $folders Current Notes settings. */
	public function __construct(private IRootFolder $files, private NotesFolderResolver $folders) {}

	/** @param string $uid Native account. @return Folder|null Existing configured root, never created. */
	public function current(string $uid): ?Folder {
		$user = $this->files->getUserFolder($uid);
		$path = ltrim(PathGuard::normalize($this->folders->path($uid)), '/');
		$node = $path === '' ? $user : ($user->nodeExists($path) ? $user->get($path) : null);
		return $node instanceof Folder ? $node : null;
	}

	/** @param Folder $root Current root. @param Node $node Candidate. @return bool Real readable ancestry reaches root. */
	public function contains(Folder $root, Node $node): bool {
		return $this->ancestors($root, $node) !== null;
	}

	/** @param Folder $root Current root. @param Node $node Candidate. @return list<Folder>|null Validated folders through root. */
	public function ancestors(Folder $root, Node $node): ?array {
		if (!$node->isReadable() || $root->getRelativePath($node->getPath()) === null) { return null; }
		$current = $node instanceof File ? $node->getParent() : $node;
		$seen = [];
		$chain = [];
		while ($current instanceof Folder) {
			$id = (string)$current->getId();
			$path = $current->getPath();
			if (!(new DecimalIdentity())->accepts($id) || isset($seen[$id . ':' . $path])
				|| !$current->isReadable() || $root->getRelativePath($path) === null) { return null; }
			$seen[$id . ':' . $path] = true;
			$chain[] = $current;
			if ($path === $root->getPath()) { return $id === (string)$root->getId() ? $chain : null; }
			$current = $current->getParent();
		}
		return null;
	}
}
