<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Searching\ContentOnlyQuery;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;
use OCA\Mcp\Modules\Files\Searching\FullTextSearchFailed;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCP\Files\ForbiddenException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\FullTextSearch\Model\ISearchResult;
use OCP\Lock\LockedException;

/**
 * Searches the full-text index and keeps the documents the actor reaches through MCP, inside the requested folder.
 *
 * The public API pages by number, promises no order between equal matches and lets no caller ask for one, so what is on
 * index page 2 depends on the order page 1 had. No call asks for it: each one takes the best matches from the first, as
 * many as could already be listed and a page more, then up to the ceiling, and leaves out the IDs listed before. While a
 * search has no more matches than the ceiling, its pages are disjoint and complete in any order the index answers. The
 * Files provider drops what the actor lost access to after the index answered, so a short answer is never taken for the
 * end, and what a call cannot settle is reported the same way with hidden documents and without them.
 */
final class ContentSearch {
	/** Best matches a search goes through, over all its pages. */
	private const CEILING = FileSearchCursor::LISTED;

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
	 * @param list<int>|null $listed IDs of the files listed before, null to start
	 * @return FileSearchPage one page, best match first
	 * @throws FullTextSearchFailed when the native search fails before anything was found
	 * @throws \Exception a failure to read the files, before anything was found
	 */
	public function page(FileSearch $search, bool $contentOnly, ?array $listed): FileSearchPage {
		$listed ??= [];
		$admitted = $seen = array_fill_keys($listed, true);
		$found = [];
		$inspected = 0;
		$fields = [];
		$ceiling = false;
		try {
			foreach (array_unique([min(self::CEILING, count($listed) + $search->limit + FilesModule::SEARCH_OVERFETCH), self::CEILING]) as $size) {
				[$documents, $fields] = $this->fetch($search, $contentOnly, $size);
				foreach ($documents as $document) {
					$id = (int)$document->getId();
					if (isset($seen[$id])) {
						continue;
					}
					$seen[$id] = true;
					try {
						$nodes = $this->visible($search, $id);
						$node = $nodes === [] ? null : self::inside($search, $nodes);
						$entry = $node === null ? null : $this->describe($search, $node, $document);
					} catch (NotFoundException) {
						// The file went away after it was indexed, like one the provider drops.
						continue;
					}
					if ($nodes !== []) {
						$admitted[$id] = true;
					}
					if ($entry === null) {
						continue;
					}
					$inspected++;
					if (count($found) === $search->limit) {
						$full = count($listed) >= self::CEILING;
						return self::result($found, $inspected, $full ? null : $listed, true, $full, $fields);
					}
					$found[] = $entry;
					$listed[] = $id;
				}
				// Told only when the actor sees every match of the window: a hidden one among them must not show.
				$ceiling = count(array_filter($documents, static fn (IIndexDocument $document): bool => isset($admitted[(int)$document->getId()]))) >= self::CEILING;
			}
		} catch (FullTextSearchFailed|NotPermittedException|ForbiddenException|LockedException|StorageNotAvailableException $failure) {
			// What was found stays valid: the next page reports the failure if it is still there.
			return $found === [] ? throw $failure : self::result($found, $inspected, count($listed) >= self::CEILING ? null : $listed, false, true, $fields);
		}
		return self::result($found, $inspected, null, false, $ceiling, $fields);
	}

	/** @param list<array<string, mixed>> $found entries @param int $inspected visible items examined @param list<int>|null $next IDs listed so far, null when no page follows @param bool $more whether another result was met @param bool $truncated whether the search stopped early @param list<string> $fields fields the search was limited to, empty for all @return FileSearchPage the page */
	private static function result(array $found, int $inspected, ?array $next, bool $more, bool $truncated, array $fields): FileSearchPage {
		return new FileSearchPage($found, $inspected, $next, $more, $truncated, $fields === [] || in_array('title', $fields, true), $fields === [] || in_array('content', $fields, true));
	}

	/**
	 * @param FileSearch $search the search
	 * @param bool $contentOnly whether only the contents may be searched
	 * @param int $size best matches to ask for
	 * @return array{list<IIndexDocument>, list<string>} the documents, and the fields the provider limited the search to, empty for all
	 * @throws FullTextSearchFailed when the native search fails, or searched more than the contents when only they were asked for
	 */
	private function fetch(FileSearch $search, bool $contentOnly, int $size): array {
		$documents = $fields = [];
		$request = ['search' => $contentOnly ? ContentOnlyQuery::text($search->query) : $search->query, 'providers' => ['files'], 'size' => $size, 'page' => 1];
		try {
			$results = $this->index?->search($request + ($contentOnly ? ['options' => ['in' => ['content']]] : []), $search->userId);
			foreach ($results ?? throw new FullTextSearchFailed() as $result) {
				if ($result instanceof ISearchResult) {
					$fields = array_values(array_unique($result->getRequest()->getLimitFields()));
					if ($contentOnly && $fields !== ['content']) {
						throw new FullTextSearchFailed('The provider did not keep the search in the contents.');
					}
					array_push($documents, ...array_values($result->getDocuments()));
				}
			}
		} catch (\Throwable $failure) {
			throw new FullTextSearchFailed(previous: $failure);
		}
		return [$documents, $fields];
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
