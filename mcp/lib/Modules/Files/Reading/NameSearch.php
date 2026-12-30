<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;
use OCA\Mcp\Modules\Files\Searching\NameLikeComparison;
use OCA\Mcp\Modules\Files\Searching\NameSearchQuery;
use OCA\Mcp\Modules\Files\Searching\SearchOrder;
use OCP\Files\Folder;
use OCP\Files\Search\ISearchOrder;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Searches file names in the database and formats only visible matches.
 *
 * Rows are ordered by file ID, so the windows of every call are the same ones. The native query offers no "ID greater
 * than", so a page goes on from the window that held its last entry and skips the IDs up to that entry. A window can
 * come back short, or empty of what a storage hides, before the end: only an empty one ends the search.
 */
final class NameSearch {
	/** Most database rows one call goes through. */
	private const CEILING = 500;
	/** Rows of a window after the first. */
	private const WINDOW = 100;

	/**
	 * @param IDBConnection $db escapes the text of a filename search
	 * @param IUserManager $userManager actor lookup for the native filename search query
	 * @param FileEntry $entries node listing entry formatter
	 * @param ?FilesAccessGuard $visibilityGuard optional resource-scope admission guard
	 */
	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private FileEntry $entries,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param FileSearch $search the search
	 * @param list<int>|null $position first row of the window to start at and ID of the last entry listed, null to start
	 * @return FileSearchPage one page, ordered by file ID; it looks one visible match ahead to know whether another follows
	 */
	public function page(FileSearch $search, ?array $position): FileSearchPage {
		[$offset, $last] = $position ?? [0, 0];
		// %, _ and \ in the term are literal: escaped the way core's own file search escapes LIKE terms.
		$term = $this->db->escapeLikeParameter($search->query);
		$pattern = match ($search->match) {
			FileSearch::EXACT => $term,
			FileSearch::PREFIX => $term . '%',
			default => '%' . $term . '%',
		};
		$found = $seen = [];
		$window = $search->limit + FilesModule::SEARCH_OVERFETCH;
		for ($rows = 0; $rows < self::CEILING; $rows += $size, $offset += $size, $window = max($window, self::WINDOW)) {
			$size = min($window, self::CEILING - $rows);
			$nodes = $search->scope->search(new NameSearchQuery(new NameLikeComparison($pattern), $size, $this->userManager->get($search->userId),
				[new SearchOrder('fileid', ISearchOrder::DIRECTION_ASCENDING)], $offset));
			if ($nodes === []) {
				return new FileSearchPage($found, count($found), null);
			}
			foreach ($nodes as $node) {
				$id = (int)$node->getId();
				if ($id > 0 && ($id <= ($position[1] ?? 0) || isset($seen[$id]))) {
					continue;
				}
				$seen[$id] = true;
				if ($node->getPath() === $search->root->getPath() || !$node->isReadable() || !($this->visibilityGuard?->isVisible($node) ?? true)) {
					continue;
				}
				if (count($found) === $search->limit) {
					return new FileSearchPage($found, count($found), [$offset, $last]);
				}
				$found[] = $this->entries->describe($search->root, $search->userId, $node) + ['id' => $id];
				$last = $id;
			}
		}
		return new FileSearchPage($found, count($found), [$offset, $last], true);
	}
}
