<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;
use OCA\Mcp\Modules\Files\Searching\FullTextSearchFailed;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCP\Files\Node;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchRequest;
use OCP\FullTextSearch\Model\ISearchResult;

/**
 * Searches the full-text index and keeps the documents the actor reaches through MCP, inside the requested folder.
 *
 * The index pages by number and size, best match first, and its own page may come back short or empty: the Files
 * provider drops what the actor lost access to. The public API gives no total and promises no order between equal
 * matches. So a call goes through a fixed number of index pages while the page is not full, whatever they bring, and
 * what it could not settle is reported the same way with hidden documents and without them. A page goes on from the
 * index page it stopped in and leaves out the IDs already listed, also when that index page comes back in another
 * order; a document that moves between two index pages may still be missed or, much later, repeated.
 */
final class ContentSearch {
	/** Documents of one index page. */
	private const SIZE = 50;
	/** Index pages one call goes through. */
	private const PAGES = 5;
	/** Visible documents after which a call that found too few in the folder stops and gives a cursor. */
	private const VISIBLE = 100;

	/**
	 * @param FileEntry $entries node listing entry formatter
	 * @param IFullTextSearchManager|null $index native full-text search
	 * @param FilesAccessGuard|null $guard resource scope and exclusions
	 */
	public function __construct(private FileEntry $entries, private ?IFullTextSearchManager $index = null, private ?FilesAccessGuard $guard = null) {
	}

	/**
	 * @param FileSearch $search the search
	 * @param bool $contentOnly whether titles are left out, as an explicit content search asks
	 * @param list<int>|null $position index page and the IDs listed last, null to start
	 * @return FileSearchPage one page, best match first
	 * @throws FullTextSearchFailed when the native search fails before anything was found
	 */
	public function page(FileSearch $search, bool $contentOnly, ?array $position): FileSearchPage {
		$listed = array_slice($position ?? [], 1);
		$seen = array_fill_keys($listed, true);
		$found = [];
		$title = !$contentOnly;
		$inspected = $visible = 0;
		for ($number = $position[0] ?? 1, $last = $number + self::PAGES; $number < $last; $number++) {
			try {
				[$documents, $titles] = $this->fetch($search, $contentOnly, $number);
			} catch (FullTextSearchFailed $failure) {
				// What was found stays valid: the next page reports the failure if it is still there.
				return $found === [] ? throw $failure : new FileSearchPage($found, $inspected, self::position($number, $listed), true, $title);
			}
			$title = $title || $titles;
			foreach ($documents as $document) {
				$id = (int)$document->getId();
				$nodes = isset($seen[$id]) ? [] : $this->visible($search, $id);
				$seen[$id] = true;
				if ($nodes === []) {
					continue;
				}
				$visible++;
				$node = self::inside($search, $nodes);
				if ($node === null) {
					continue;
				}
				$inspected++;
				if (count($found) === $search->limit) {
					return new FileSearchPage($found, $inspected, self::position($number, $listed), false, $title);
				}
				$found[] = $this->describe($search, $node, $document);
				$listed[] = $id;
			}
			if ($visible >= self::VISIBLE && count($found) < $search->limit) {
				return new FileSearchPage($found, $inspected, self::position($number + 1, $listed), true, $title);
			}
		}
		return new FileSearchPage($found, $inspected, null, false, $title);
	}

	/** @param int $number index page to go on from @param list<int> $listed IDs listed so far, in order @return list<int> the position the cursor seals */
	private static function position(int $number, array $listed): array {
		return [$number, ...array_slice($listed, -FileSearchCursor::LISTED)];
	}

	/**
	 * @param FileSearch $search the search
	 * @param bool $contentOnly whether to ask the Files provider to leave titles out
	 * @param int $number page of the index, from 1
	 * @return array{list<IIndexDocument>, bool} the documents of the page, and whether titles were searched too
	 * @throws FullTextSearchFailed when the native search fails
	 */
	private function fetch(FileSearch $search, bool $contentOnly, int $number): array {
		$documents = [];
		$titles = false;
		$request = ['search' => $search->query, 'providers' => ['files'], 'size' => self::SIZE, 'page' => $number];
		try {
			$results = $this->index?->search($request + ($contentOnly ? ['options' => ['in' => ['content']]] : []), $search->userId);
			foreach ($results ?? throw new FullTextSearchFailed() as $result) {
				if ($result instanceof ISearchResult) {
					array_push($documents, ...array_values($result->getDocuments()));
					$titles = $titles || self::searchesTitles($result->getRequest());
				}
			}
		} catch (\Throwable $failure) {
			throw new FullTextSearchFailed(previous: $failure);
		}
		return [$documents, $titles];
	}

	/** @param ISearchRequest $request the request as the provider left it @return bool false only when the provider took the limit to the content */
	private static function searchesTitles(ISearchRequest $request): bool {
		return array_values(array_unique($request->getLimitFields())) !== ['content'];
	}

	/** @param FileSearch $search the search @param int $id file id of the index @return list<Node> where the actor reaches the file through MCP, the first one readable; empty otherwise */
	private function visible(FileSearch $search, int $id): array {
		$nodes = $id > 0 ? $search->root->getById($id) : [];
		$nodes = $nodes === [] ? [] : array_values($this->guard?->filter($nodes) ?? $nodes);
		return $nodes === [] || $nodes[0]->getPath() === $search->root->getPath() || !$nodes[0]->isReadable() ? [] : $nodes;
	}

	/** @param FileSearch $search the search @param non-empty-list<Node> $nodes visible places of one file @return Node|null the one to list, null when none is inside the folder */
	private static function inside(FileSearch $search, array $nodes): ?Node {
		if ($search->path === '/') {
			return $nodes[0];
		}
		foreach ($nodes as $node) {
			if (str_starts_with($node->getPath(), $search->scope->getPath() . '/') && $node->isReadable()) {
				return $node;
			}
		}
		return null;
	}

	/** @param FileSearch $search the search @param Node $node admitted file @param IIndexDocument $document its document in the index @return array<string, mixed> its entry, with the excerpts of a file that may be downloaded */
	private function describe(FileSearch $search, Node $node, IIndexDocument $document): array {
		$excerpts = [];
		foreach (DownloadPermission::allows($node) ? $document->getExcerpts() : [] as $item) {
			$text = is_array($item) ? ($item['excerpt'] ?? null) : $item;
			$text = is_string($text) ? trim(strip_tags($text)) : '';
			if ($text !== '') {
				$excerpts[] = $text;
			}
		}
		return $this->entries->describe($search->root, $search->userId, $node) + ['id' => (int)$node->getId()] + ($excerpts === [] ? [] : ['excerpts' => $excerpts]);
	}
}
