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
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Modules\Files\Presentation\SearchReport;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Modules\Files\Searching\FullTextSearchFailed;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;

/**
 * Searches file contents or names inside the actor view, and says in every answer which of the two ran.
 *
 * Only `auto` may answer with names when the full-text search cannot run, and it says so. A caller that asked for the
 * content, or that continues a content search, gets an error and no results by name.
 */
final class SearchFilesHandler {
	/** Search the content when the full-text search is active, the names otherwise. */
	public const AUTO = 'auto';

	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param FullTextAvailability $availability full-text provider availability check
	 * @param NameSearch $names search by file name
	 * @param ContentSearch $contents full-text search
	 * @param FileSearchCursor $cursors the sealed page cursor
	 * @param ?FilesAccessGuard $visibilityGuard optional resource-scope admission guard
	 */
	public function __construct(
		private FilesCallContext $context,
		private FullTextAvailability $availability,
		private NameSearch $names,
		private ContentSearch $contents,
		private FileSearchCursor $cursors,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> textual search result and structured browser entries, or an error without results
	 * @throws ToolFailure when the folder is not a visible folder or the cursor is not one of this search
	 * @throws ArgumentValidationException for a malformed path, or a name match asked of the content search
	 */
	public function handle(array $arguments, string $userId): array {
		$mode = (string)($arguments['mode'] ?? self::AUTO);
		$path = PathGuard::normalize((string)($arguments['path'] ?? '/'));
		if ($mode === FileSearchCursor::CONTENT && isset($arguments['match'])) {
			throw new ArgumentValidationException('Invalid argument: match', 'match', SearchMessages::matchNeedsNames());
		}
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId, $mode, $path): array {
			$search = new FileSearch($userId, $root, $this->scope($root, $path), $path, (string)$arguments['query'],
				(string)($arguments['match'] ?? FileSearch::SUBSTRING), (int)$arguments['limit']);
			[$backend, $position] = isset($arguments['cursor']) ? $this->cursors->read((string)$arguments['cursor'], $search) : [null, null];
			// Choosing how names match is asking for names: the full-text search could only ignore it.
			$wanted = $mode === self::AUTO && isset($arguments['match']) ? FileSearchCursor::NAME : $mode;
			if ($backend !== null && $wanted !== self::AUTO && $wanted !== $backend) {
				throw new ToolFailure(SearchMessages::invalidCursor());
			}
			return $this->search($search, $backend ?? $wanted, $position);
		});
	}

	/** @param Folder $root the actor's root @param string $path normalized folder @return Folder where to search; a hidden folder answers like a missing one @throws ToolFailure when it is not a visible folder */
	private function scope(Folder $root, string $path): Folder {
		$scope = $path === '/' ? $root : NodeAccess::get($root, $path, $this->visibilityGuard);
		return $scope instanceof Folder ? $scope : throw new ToolFailure(FilesMessages::notAFolder());
	}

	/**
	 * @param FileSearch $search the search
	 * @param string $wanted {@see self::AUTO}, or the only backend that may answer
	 * @param list<int>|null $position where that backend goes on, null to start
	 * @return array<string,mixed> MCP result
	 */
	private function search(FileSearch $search, string $wanted, ?array $position): array {
		$active = $this->availability->available($search->userId);
		$notice = null;
		if ($wanted !== FileSearchCursor::NAME) {
			if ($active) {
				try {
					$page = $this->contents->page($search, $position);
					return $this->answer($search, SearchReport::content($search, $page, $this->cursors->issue($search, FileSearchCursor::CONTENT, $page->next)), $page->entries);
				} catch (\Throwable $failure) {
					if ($wanted === FileSearchCursor::CONTENT && !$failure instanceof FullTextSearchFailed) {
						throw $failure;
					}
				}
			}
			if ($wanted === FileSearchCursor::CONTENT) {
				return ToolResult::json(SearchReport::refused($search, $active)) + ['isError' => true];
			}
			$notice = $active ? SearchMessages::fallbackNotice() : SearchMessages::nameOnlyNotice();
			$active = false;
		}
		$page = $this->names->page($search, $position);
		return $this->answer($search, SearchReport::name($search, $page, $this->cursors->issue($search, FileSearchCursor::NAME, $page->next), $active, $notice), $page->entries);
	}

	/** @param FileSearch $search the search @param array<string,mixed> $report what was searched @param list<array<string,mixed>> $entries admitted entries @return array<string,mixed> the report and the files, with the browser data beside them */
	private function answer(FileSearch $search, array $report, array $entries): array {
		return FilesBrowserResult::render($report + ['files' => FilesBrowserResult::textEntries($entries)], $entries, ['kind' => 'search', 'query' => $search->query]);
	}
}
