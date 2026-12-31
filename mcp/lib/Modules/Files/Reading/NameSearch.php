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
use OCP\Files\ForbiddenException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Search\ISearchOrder;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\LockedException;

/**
 * Searches file names in the database and formats only visible matches.
 *
 * Rows are ordered by file ID, so the windows of every call are the same ones. The native query offers no "ID greater
 * than", so a page goes on from the window that showed another match and skips the IDs up to its last entry. A storage
 * can hide rows after the window was cut, so a short or empty window proves nothing: a page that is not full always goes
 * through the same number of rows, and answers the same with hidden matches and without any.
 */
final class NameSearch {
	/** Most database rows one call goes through. */
	private const CEILING = 500;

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
	 * @throws \Exception a failure to read the files, before anything was found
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
		try {
			for ($rows = 0; $rows < self::CEILING; $rows += $size, $offset += $size, $window = self::CEILING) {
				$size = min($window, self::CEILING - $rows);
				$nodes = $search->scope->search(new NameSearchQuery(new NameLikeComparison($pattern), $size, $this->userManager->get($search->userId),
					[new SearchOrder('fileid', ISearchOrder::DIRECTION_ASCENDING)], $offset));
				foreach ($nodes as $node) {
					$id = (int)$node->getId();
					if ($id > 0 && ($id <= ($position[1] ?? 0) || isset($seen[$id]))) {
						continue;
					}
					$seen[$id] = true;
					try {
						if ($node->getPath() === $search->root->getPath() || !$node->isReadable() || !($this->visibilityGuard?->isVisible($node) ?? true)) {
							continue;
						}
						$entry = $this->entries->describe($search->root, $search->userId, $node) + ['id' => $id];
					} catch (NotFoundException) {
						// The file went away while the search ran.
						continue;
					}
					if (count($found) === $search->limit) {
						return new FileSearchPage($found, count($found) + 1, [$offset, $last], true);
					}
					$found[] = $entry;
					$last = $id;
				}
			}
		} catch (NotFoundException|NotPermittedException|ForbiddenException|LockedException|StorageNotAvailableException $failure) {
			// What was found stays valid: the next page reports the failure if it is still there.
			return $found === [] ? throw $failure : new FileSearchPage($found, count($found), [$offset, $last], false, true);
		}
		return new FileSearchPage($found, count($found), null);
	}
}
