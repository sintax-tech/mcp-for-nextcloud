<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Reading\FileEntry;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * One page of the files and folders that carry a user-visible system tag, inside a folder the actor reaches.
 *
 * The tag is resolved first ({@see VisibleTagLookup}). The native search by tag name and user
 * (Folder::searchBySystemTag) then gives only candidates: for an administrator it also matches invisible tags with the
 * same name (QuerySearchHelper::equipQueryForSystemTags filters visibility only for other users). So before anything
 * about a candidate is described, the native mapper must confirm that it carries the resolved tag ID
 * (ISystemTagObjectMapper::haveTag), and the Files gate must admit it and every alias of it in the actor's root
 * (scope, exclusion tags, Guests). A refused candidate leaves no trace: no name, ID, count or log. The page is the
 * native one, so it can come back with fewer entries than the limit, or none, while next_offset says where the native
 * search goes on; nothing loops to fill it. A failing mapper or catalog fails the whole call.
 */
final class SearchByTagHandler {
	/** Page size when the caller gives none. */
	public const DEFAULT_LIMIT = 50;
	/** Largest page a call may ask for. */
	public const MAX_LIMIT = 100;

	/**
	 * @param FilesCallContext $context actor-root admission and node-error mapping
	 * @param FilesAccessGuard $guard Files scope, Guests external storage, exclusion tags and backups
	 * @param VisibleTagLookup $tags the one user-visible tag with the requested name
	 * @param ISystemTagObjectMapper $mapper native confirmation that a candidate carries that tag
	 * @param FileEntry $entries the entry of a listed file or folder
	 */
	public function __construct(
		private FilesCallContext $context,
		private FilesAccessGuard $guard,
		private VisibleTagLookup $tags,
		private ISystemTagObjectMapper $mapper,
		private FileEntry $entries,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments: tag, optional folder, limit and offset
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the tag, the folder, the native page bounds, next_offset and the files
	 * @throws ToolFailure when the tag is not one visible tag, or the folder is not a visible folder
	 */
	public function handle(array $arguments, string $userId): array {
		$name = (string)$arguments['tag'];
		$folder = isset($arguments['folder']) ? PathGuard::normalize((string)$arguments['folder'], 'folder') : '/';
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$offset = (int)($arguments['offset'] ?? 0);
		return $this->context->run($userId, function (Folder $root) use ($name, $folder, $limit, $offset, $userId): array {
			$tag = $this->tags->find($name);
			// A hidden folder answers like a missing one, as in the image search: an empty list would tell it is there.
			$scope = NodeAccess::getBase($root, $folder, $this->guard);
			if (!$scope instanceof Folder) {
				throw new ToolFailure(FilesMessages::notAFolder());
			}
			$candidates = $scope->searchBySystemTag($tag->getName(), $userId, $limit, $offset);
			[$files, $seen] = [[], []];
			foreach ($candidates as $node) {
				// The same file reached twice in the folder (two mounts) is listed once.
				if (!isset($seen[(int)$node->getId()]) && $this->carries($root, $node, (string)$tag->getId())) {
					$seen[(int)$node->getId()] = true;
					$files[] = $this->entries->describe($root, $userId, $node);
				}
			}
			return ToolResult::json([
				'tag' => ['id' => (string)$tag->getId(), 'name' => $tag->getName()],
				'folder' => $folder,
				'offset' => $offset,
				'limit' => $limit,
				'next_offset' => count($candidates) >= $limit ? $offset + $limit : null,
				'files' => $files,
			]);
		});
	}

	/**
	 * @param Folder $root the actor's root
	 * @param Node $node a native candidate
	 * @param string $tagId the resolved visible tag
	 * @return bool whether the candidate may be listed: not the root, readable, carrying the tag, and admitted on every alias
	 * @throws \Throwable when the native mapper or the Files scope fails: the call fails closed
	 */
	private function carries(Folder $root, Node $node, string $tagId): bool {
		$id = (int)$node->getId();
		if ($id <= 0 || $node->getPath() === $root->getPath() || !$node->isReadable()
			|| !$this->mapper->haveTag([(string)$id], 'files', $tagId) || !$this->guard->isVisible($node)) {
			return false;
		}
		$aliases = $root->getById($id);
		foreach ($aliases as $alias) {
			if (!$alias->isReadable() || !$this->guard->isVisible($alias)) {
				return false;
			}
		}
		return $aliases !== [];
	}
}
