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
use OCA\Mcp\Modules\Files\Images\ImageSearchMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Reading\FileEntry;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * One page of the files and folders that carry a user-visible system tag, inside a folder the actor reaches.
 *
 * The tag is resolved first ({@see VisibleTagLookup}). The native search by tag name ({@see TaggedCandidates}) then
 * gives only candidates: for an administrator it also matches invisible tags with the same name. So before anything
 * about a candidate is described, the native mapper must confirm that it carries the resolved tag ID
 * (ISystemTagObjectMapper::haveTag), and the Files gate must admit it and every alias of it in the actor's root
 * (scope, exclusion tags, Guests). A refused candidate leaves no trace: no name, ID, count or log. Before the page goes
 * out the tag is resolved again and must still be the same visible tag; otherwise the page is dropped. The page is one
 * window of native rows: it can hold fewer entries than the limit, or none, while next_cursor says where the search
 * goes on ({@see TagSearchCursor}); nothing loops to fill it. A failing mapper or catalog fails the whole call.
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
	 * @param TaggedCandidates $candidates one stable window of the native rows
	 * @param TagSearchCursor $cursors the sealed page cursor
	 * @param ISystemTagObjectMapper $mapper native confirmation that a candidate carries that tag
	 * @param FileEntry $entries the entry of a listed file or folder
	 */
	public function __construct(
		private FilesCallContext $context,
		private FilesAccessGuard $guard,
		private VisibleTagLookup $tags,
		private TaggedCandidates $candidates,
		private TagSearchCursor $cursors,
		private ISystemTagObjectMapper $mapper,
		private FileEntry $entries,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments: tag, optional folder, limit and cursor
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the tag, the folder, the limit, next_cursor and the files
	 * @throws ToolFailure when the tag is not one visible tag (now and when the page ends), the folder is not a visible
	 *     folder, or the cursor is not one of this search
	 */
	public function handle(array $arguments, string $userId): array {
		$name = (string)$arguments['tag'];
		$folder = isset($arguments['folder']) ? PathGuard::normalize((string)$arguments['folder'], 'folder') : '/';
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$cursor = isset($arguments['cursor']) ? (string)$arguments['cursor'] : null;
		return $this->context->run($userId, function (Folder $root) use ($name, $folder, $limit, $cursor, $userId): array {
			$tag = $this->tags->find($name);
			$position = $this->cursors->read($cursor, $userId, (string)$tag->getId(), $folder);
			// A hidden folder answers like a missing one, as in the image search: an empty list would tell it is there.
			$scope = NodeAccess::getBase($root, $folder, $this->guard);
			if (!$scope instanceof Folder) {
				throw new ToolFailure(FilesMessages::notAFolder());
			}
			$rows = $this->candidates->window($scope, $tag->getName(), $userId, $limit, $position['offset']);
			[$files, $after] = [[], $position['after']];
			foreach ($rows as $node) {
				// Rows are ordered by ID: one at or below the file listed last repeats a file already handled.
				if ((int)$node->getId() > $after && $this->carries($root, $node, (string)$tag->getId())) {
					$after = (int)$node->getId();
					$files[] = $this->entries->describe($root, $userId, $node);
				}
			}
			$this->assertStill($tag, $name);
			$next = count($rows) < $limit ? null : $this->cursors->issue($userId, (string)$tag->getId(), $folder, $position['offset'] + $limit, $after);
			return ToolResult::json([
				'tag' => \OCA\Mcp\Modules\Files\Tagging\FileTagList::display(['id' => (string)$tag->getId(), 'name' => $tag->getName()]),
				'folder' => $folder,
				'limit' => $limit,
				'next_cursor' => $next,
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

	/**
	 * The tag resolved again once the page is built: renamed, made invisible, selected as an exclusion tag or gone, it
	 * drops the page with the same refusal as an unknown tag.
	 *
	 * @param ISystemTag $tag the tag the page was built for
	 * @param string $name the name the caller gave
	 * @return void
	 * @throws ToolFailure the tag-not-found refusal when the name no longer resolves to that same visible tag
	 */
	private function assertStill(ISystemTag $tag, string $name): void {
		try {
			$again = $this->tags->find($name);
		} catch (ToolFailure) {
			throw new ToolFailure(ImageSearchMessages::tagNotFound());
		}
		// find() already demands the exact name, user visibility and no exclusion: what is left is the same ID.
		if ((string)$again->getId() !== (string)$tag->getId()) {
			throw new ToolFailure(ImageSearchMessages::tagNotFound());
		}
	}
}
