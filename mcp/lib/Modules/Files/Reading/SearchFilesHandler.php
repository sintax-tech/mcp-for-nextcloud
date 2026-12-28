<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCP\Files\Folder;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCP\FullTextSearch\IFullTextSearchManager;
use OCP\FullTextSearch\Model\ISearchResult;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\FilesCallContext;

/** Runs the operation that searches indexed text with a filename fallback inside the actor view. */
final class SearchFilesHandler {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param FullTextAvailability $availability full-text provider availability check
	 * @param NameSearch $names filename search fallback
	 * @param FileEntry $entries node listing entry formatter
	 * @param ?IFullTextSearchManager $ftsManager optional full-text search provider
	 * @param ?FilesAccessGuard $visibilityGuard optional resource-scope admission guard
	 */
	public function __construct(
		private FilesCallContext $context,
		private FullTextAvailability $availability,
		private NameSearch $names,
		private FileEntry $entries,
		private ?IFullTextSearchManager $ftsManager = null,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> textual search result and structured browser entries
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId): array {
			$results = $this->search($root, $userId, $arguments['query'], (int)$arguments['limit'], (string)($arguments['mode'] ?? 'auto'));
			$entries = $results['files'];
			$results['files'] = FilesBrowserResult::textEntries($entries);
			return FilesBrowserResult::render($results, $entries, ['kind' => 'search', 'query' => $arguments['query']]);
		});
	}

	/**
	 * @return array{search_mode:string, full_text_active:bool, notice?:string, files:list<array<string,mixed>>}
	 * @param Folder $root actor folder used to resolve relative paths
	 * @param string $userId authenticated actor identifier
	 * @param string $query search text supplied by the caller
	 * @param int $limit maximum number of results
	 * @param string $mode requested filename or full-text search mode
	 */
	private function search(Folder $root, string $userId, string $query, int $limit, string $mode = 'auto'): array {
		if ($mode === 'name') {
			return [
				'search_mode' => 'name_only',
				'full_text_active' => $this->availability->available($userId),
				'files' => $this->names->search($root, $userId, $query, $limit),
			];
		}

		if (!$this->availability->available($userId)) {
			return [
				'search_mode' => 'name_only',
				'full_text_active' => false,
				'notice' => ReadingMessages::searchNameOnlyNotice(),
				'files' => $this->names->search($root, $userId, $query, $limit),
			];
		}

		try {
			$results = $this->ftsManager->search([
				'search' => $query,
				'providers' => ['files'],
				'size' => $limit + FilesModule::SEARCH_OVERFETCH,
				'page' => 1,
			], $userId);

			$files = [];
			$seen = [];
			foreach ($results as $result) {
				if (!$result instanceof ISearchResult) {
					continue;
				}
				foreach ($result->getDocuments() as $doc) {
					$fileId = (int)$doc->getId();
					if ($fileId <= 0) {
						continue;
					}
					$nodes = $root->getById($fileId);
					if ($nodes === []) {
						continue;
					}
					$visibleNodes = ($this->visibilityGuard?->filter($nodes) ?? array_values($nodes));
					if ($visibleNodes === []) {
						continue;
					}
					$node = $visibleNodes[0];
					if ($node->getPath() === $root->getPath() || !$node->isReadable()) {
						continue;
					}
					if (isset($seen[$node->getId()])) {
						continue;
					}
					$seen[$node->getId()] = true;

					$snippets = [];
					foreach (DownloadPermission::allows($node) ? $doc->getExcerpts() : [] as $item) {
						if (is_array($item) && isset($item['excerpt']) && is_string($item['excerpt'])) {
							$snippets[] = trim(strip_tags($item['excerpt']));
						} elseif (is_string($item)) {
							$snippets[] = trim(strip_tags($item));
						}
					}
					$snippets = array_values(array_filter($snippets, static fn (string $s) => $s !== ''));

					$entry = $this->entries->describe($root, $userId, $node) + ['id' => (int)$node->getId()];
					if ($snippets !== []) {
						$entry['excerpts'] = $snippets;
					}
					$files[] = $entry;
					if (count($files) >= $limit) {
						break 2;
					}
				}
			}

			return [
				'search_mode' => 'content',
				'full_text_active' => true,
				'files' => $files,
			];
		} catch (\Throwable) {
			return [
				'search_mode' => 'name_only',
				'full_text_active' => false,
				'notice' => ReadingMessages::searchFallbackNotice(),
				'files' => $this->names->search($root, $userId, $query, $limit),
			];
		}
	}
}
