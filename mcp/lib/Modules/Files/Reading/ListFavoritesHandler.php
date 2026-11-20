<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * One page of the actor's own favorite files and folders that MCP may show, in path order.
 *
 * The favorite IDs come from {@see FavoriteSet}; each is resolved in the actor's root, where it must exist, be
 * readable and be admitted by the Files gate on every alias (scope, exclusion tags, Guests). The page is cut only
 * after that filter, so offsets and next_offset count shown favorites only: a hidden, removed or unreachable favorite
 * leaves no name, ID or count. When Nextcloud cannot read the favorites the call fails; it never answers an empty
 * list for an unknown state. At most {@see self::MAX_INSPECTED} favorites are looked at; beyond that, complete is false.
 * Nothing is written.
 */
final class ListFavoritesHandler {
	/** Page size when the caller gives none. */
	public const DEFAULT_LIMIT = 50;
	/** Largest page a call may ask for. */
	public const MAX_LIMIT = 200;
	/** Most favorites one call resolves, lowest IDs first. */
	public const MAX_INSPECTED = 1000;

	/**
	 * @param FilesCallContext $context actor-root admission and node-error mapping
	 * @param FilesAccessGuard $guard Files scope, Guests external storage, exclusion tags and backups
	 * @param FavoriteSet $favorites the actor's own favorites, read natively
	 * @param FileEntry $entries the entry of a listed file or folder
	 */
	public function __construct(
		private FilesCallContext $context,
		private FilesAccessGuard $guard,
		private FavoriteSet $favorites,
		private FileEntry $entries,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments: optional limit and offset
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the page: offset, limit, next_offset, complete and the files
	 * @throws ToolFailure when Nextcloud cannot read the actor's favorites
	 */
	public function handle(array $arguments, string $userId): array {
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$offset = (int)($arguments['offset'] ?? 0);
		return $this->context->run($userId, function (Folder $root) use ($limit, $offset, $userId): array {
			$ids = $this->favorites->ids($userId) ?? throw new ToolFailure(FavoriteMessages::unavailable());
			sort($ids);
			$shown = [];
			foreach (array_slice($ids, 0, self::MAX_INSPECTED) as $id) {
				$node = $this->reachable($root, $id);
				if ($node !== null) {
					$shown[] = $this->entries->describe($root, $userId, $node);
				}
			}
			usort($shown, static fn (array $a, array $b): int => strcasecmp($a['path'], $b['path']) ?: strcmp($a['path'], $b['path']));
			return ToolResult::json([
				'offset' => $offset,
				'limit' => $limit,
				'next_offset' => $offset + $limit < count($shown) ? $offset + $limit : null,
				'complete' => count($ids) <= self::MAX_INSPECTED,
				'files' => array_slice($shown, $offset, $limit),
			]);
		});
	}

	/**
	 * @param Folder $root the actor's root
	 * @param int $id a favorite file ID
	 * @return Node|null the node to show, null when it is gone, is the root, or any alias of it is unreadable or hidden
	 * @throws \Throwable when the Files scope cannot be read: the call fails closed
	 */
	private function reachable(Folder $root, int $id): ?Node {
		$aliases = $id > 0 ? $root->getById($id) : [];
		foreach ($aliases as $alias) {
			if ($alias->getPath() === $root->getPath() || !$alias->isReadable() || !$this->guard->isVisible($alias)) {
				return null;
			}
		}
		return $aliases[0] ?? null;
	}
}
