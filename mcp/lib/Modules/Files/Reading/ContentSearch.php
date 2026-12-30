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
use OCA\Mcp\Modules\Files\Searching\FullTextSearchFailed;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCP\Files\Node;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchResult;

/**
 * Searches the full-text index and keeps the documents the actor reaches through MCP, inside the requested folder.
 *
 * The index pages by number and size, best match first, and its own page may come back short: the Files provider drops
 * what the actor lost access to. The public API gives no total either, so the search ends at the first page without a
 * document this call has not met yet, never at a short one.
 */
final class ContentSearch {
	/** Most index entries one call goes through. */
	private const CEILING = 500;

	/**
	 * @param FileEntry $entries node listing entry formatter
	 * @param IFullTextSearchManager|null $index native full-text search
	 * @param FilesAccessGuard|null $guard resource scope and exclusions
	 */
	public function __construct(private FileEntry $entries, private ?IFullTextSearchManager $index = null, private ?FilesAccessGuard $guard = null) {
	}

	/**
	 * @param FileSearch $search the search
	 * @param list<int>|null $position index page, first document of it and page size, null to start
	 * @return FileSearchPage one page, best match first
	 * @throws FullTextSearchFailed when the native search fails
	 */
	public function page(FileSearch $search, ?array $position): FileSearchPage {
		[$number, $first, $size] = $position ?? [1, 0, $search->limit + FilesModule::SEARCH_OVERFETCH];
		$found = $seen = [];
		$inspected = $walked = 0;
		do {
			$ended = true;
			foreach ($this->fetch($search, $number, $size) as $index => $document) {
				$id = (int)$document->getId();
				if (isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				$ended = false;
				$nodes = $index < $first ? [] : $this->visible($search, $id);
				if ($nodes === []) {
					continue;
				}
				$node = self::inside($search, $nodes);
				if ($node !== null && count($found) === $search->limit) {
					return new FileSearchPage($found, $inspected, [$number, $index, $size]);
				}
				$inspected++;
				if ($node !== null) {
					$found[] = $this->describe($search, $node, $document);
				}
			}
			$number++;
			$first = 0;
			$walked += $size;
		} while (!$ended && $walked + $size <= self::CEILING);
		return new FileSearchPage($found, $inspected, $ended ? null : [$number, 0, $size], !$ended);
	}

	/**
	 * @param FileSearch $search the search
	 * @param int $number page of the index, from 1
	 * @param int $size entries of an index page
	 * @return list<IIndexDocument> the documents of the page
	 * @throws FullTextSearchFailed when the native search fails
	 */
	private function fetch(FileSearch $search, int $number, int $size): array {
		$documents = [];
		try {
			$results = $this->index?->search(['search' => $search->query, 'providers' => ['files'], 'size' => $size, 'page' => $number], $search->userId);
			foreach ($results ?? throw new FullTextSearchFailed() as $result) {
				if ($result instanceof ISearchResult) {
					array_push($documents, ...array_values($result->getDocuments()));
				}
			}
		} catch (\Throwable $failure) {
			throw new FullTextSearchFailed(previous: $failure);
		}
		return $documents;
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
