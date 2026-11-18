<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use Throwable;

/**
 * Resolves the file of a file conversation in the actor's own tree, by path or by the id Talk stores as objectId.
 *
 * Every alias of the id in that tree must be a regular file, pass the Files gate (scope, Guests external storage,
 * exclusion tags, backups) and be readable, as in the Activity references: a file reached through one clean path
 * cannot be shown while another alias of it is excluded. Anything that fails, or cannot be resolved, is null: a
 * hidden file and a missing one are the same answer. Nothing is listed, created or written.
 */
final class FileAliases {
	/** More aliases than this are refused instead of being checked one by one. */
	private const MAX_ALIASES = 50;

	/**
	 * @param ActorRoot $actorRoot the actor's canonical root with its mounts set up
	 * @param FilesAccessGuard $guard Files scope, Guests external storage, exclusion tags and backups
	 */
	public function __construct(
		private ActorRoot $actorRoot,
		private FilesAccessGuard $guard,
	) {
	}

	/**
	 * The file at a path of the actor's tree, once every alias of its id passed.
	 *
	 * @param string $userId authenticated actor, already admitted to Files
	 * @param string $path path relative to the actor's root, with or without a leading slash
	 * @return FileTarget|null null when the path is no regular file the actor may see through every alias
	 * @throws ArgumentValidationException when the path tries to leave the root
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function byPath(string $userId, string $path): ?FileTarget {
		$normalized = PathGuard::normalize($path);
		if ($normalized === '/') {
			return null; // the root is a folder, never the file of a conversation
		}
		try {
			$root = $this->actorRoot->get($userId);
			$node = $root->get(ltrim($normalized, '/'));
			if (!$node instanceof File || $this->aliases($root, (int)$node->getId()) === []) {
				return null;
			}
			return new FileTarget((int)$node->getId(), $node->getName(), $normalized);
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * The file of a Talk objectId, shown at its first alias by path.
	 *
	 * @param string $userId authenticated actor, already admitted to Files
	 * @param int $id native file id
	 * @return FileTarget|null null when the id is no regular file the actor may see through every alias
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function byId(string $userId, int $id): ?FileTarget {
		try {
			$root = $this->actorRoot->get($userId);
			$nodes = $this->aliases($root, $id);
			if ($nodes === []) {
				return null;
			}
			usort($nodes, static fn (Node $a, Node $b): int => $a->getPath() <=> $b->getPath());
			$path = $root->getRelativePath($nodes[0]->getPath());
			return is_string($path) ? new FileTarget($id, $nodes[0]->getName(), '/' . ltrim($path, '/')) : null;
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Every alias of the id in the actor's tree, or none when any of them fails.
	 *
	 * @param Folder $root the actor's root
	 * @param int $id native file id
	 * @return list<Node> the aliases, all regular, visible, readable files inside the root
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	private function aliases(Folder $root, int $id): array {
		if ($id <= 0) {
			return [];
		}
		$nodes = $root->getById($id);
		if ($nodes === [] || count($nodes) > self::MAX_ALIASES) {
			return [];
		}
		foreach ($nodes as $node) {
			if (!$node instanceof File || (int)$node->getId() !== $id || !$this->guard->isVisible($node) || !$node->isReadable()
				|| $root->getRelativePath($node->getPath()) === null) {
				return [];
			}
		}
		return array_values($nodes);
	}
}
