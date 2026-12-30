<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Modules\Files\Presentation\SearchReport;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;
use OCA\Mcp\Modules\Files\Searching\FullTextSearchFailed;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCP\Files\StorageNotAvailableException;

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
	 * @return array<string,mixed> textual search result and structured browser entries
	 * @throws ToolFailure with the report as its text, when the folder is not a visible folder, the cursor is not one of this search or a content search cannot run
	 * @throws ArgumentValidationException for a malformed path, or a name match asked of the content search
	 */
	public function handle(array $arguments, string $userId): array {
		$mode = (string)($arguments['mode'] ?? self::AUTO);
		$path = PathGuard::normalize((string)($arguments['path'] ?? '/'));
		if ($mode === FileSearchCursor::CONTENT && isset($arguments['match'])) {
			throw new ArgumentValidationException('Invalid argument: match', 'match', SearchMessages::matchNeedsNames());
		}
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId, $mode, $path): array {
			$active = $this->availability->available($userId);
			$search = new FileSearch($userId, $root, $this->scope($root, $path, $active), $path, (string)$arguments['query'],
				(string)($arguments['match'] ?? FileSearch::SUBSTRING), (int)$arguments['limit']);
			// Choosing how names match is asking for names: the full-text search could only ignore it.
			$wanted = $mode === self::AUTO && isset($arguments['match']) ? FileSearchCursor::NAME : $mode;
			$position = null;
			if (isset($arguments['cursor'])) {
				try {
					[$backend, $position] = $this->cursors->read((string)$arguments['cursor'], $search);
				} catch (ToolFailure) {
					$backend = null;
				}
				if ($backend === null || ($wanted !== self::AUTO && $wanted !== $backend)) {
					throw SearchReport::refusal(SearchReport::INVALID_CURSOR, SearchMessages::invalidCursor(), $path, $active);
				}
				$wanted = $backend;
			}
			return $this->search($search, $wanted, $position, $active);
		});
	}

	/**
	 * @param Folder $root the actor's root
	 * @param string $path normalized folder
	 * @param bool $active whether the full-text search is active, for the report
	 * @return Folder where to search
	 * @throws ToolFailure the report, when it is not a visible folder or its storage does not answer; a hidden folder answers like a missing one
	 */
	private function scope(Folder $root, string $path, bool $active): Folder {
		if ($path === '/') {
			return $root;
		}
		try {
			$scope = NodeAccess::run(fn () => NodeAccess::get($root, $path, $this->visibilityGuard));
			$refusal = FilesMessages::notAFolder();
		} catch (StorageNotAvailableException) {
			// The folder may exist: its storage does not answer, which is not a missing folder.
			throw SearchReport::refusal(SearchReport::FILES_FAILED, SearchMessages::filesUnavailable(), $path, $active);
		} catch (ToolFailure $failure) {
			$scope = null;
			$refusal = $failure->getMessage();
		}
		return $scope instanceof Folder ? $scope : throw SearchReport::refusal(SearchReport::FOLDER_UNAVAILABLE, $refusal, $path, $active);
	}

	/**
	 * @param FileSearch $search the search
	 * @param string $wanted {@see self::AUTO}, or the only backend that may answer
	 * @param list<int>|null $position where that backend goes on, null to start
	 * @param bool $active whether the full-text search is active
	 * @return array<string,mixed> MCP result
	 * @throws ToolFailure the report, when only the content may answer and it could not be searched
	 */
	private function search(FileSearch $search, string $wanted, ?array $position, bool $active): array {
		$notice = null;
		if ($wanted !== FileSearchCursor::NAME) {
			if ($active) {
				// The automatic mode keeps the search it always made, over contents and titles, on every page.
				$backend = $wanted === self::AUTO ? FileSearchCursor::CONTENT_AND_TITLE : $wanted;
				try {
					$page = $this->page($search, true, fn (): FileSearchPage => $this->contents->page($search, $backend === FileSearchCursor::CONTENT, $position));
					return $this->answer($search, SearchReport::content($search, $page, $this->cursors->issue($search, $backend, $page->next)), $page->entries);
				} catch (\Throwable $failure) {
					if ($wanted !== self::AUTO) {
						throw $failure instanceof FullTextSearchFailed ? SearchReport::refusal(SearchReport::FAILED, SearchMessages::contentFailed(), $search->path, true) : $failure;
					}
				}
			} elseif ($wanted !== self::AUTO) {
				throw SearchReport::refusal(SearchReport::UNAVAILABLE, SearchMessages::contentUnavailable(), $search->path, false);
			}
			$notice = $active ? SearchMessages::fallbackNotice() : SearchMessages::nameOnlyNotice();
			$active = false;
		}
		$page = $this->page($search, $active, fn (): FileSearchPage => $this->names->page($search, $position));
		return $this->answer($search, SearchReport::name($search, $page, $this->cursors->issue($search, FileSearchCursor::NAME, $page->next), $active, $notice), $page->entries);
	}

	/**
	 * @param FileSearch $search the search
	 * @param bool $active whether the full-text search is active, for the report
	 * @param callable(): FileSearchPage $read reads one page
	 * @return FileSearchPage the page
	 * @throws ToolFailure the report, when the files could not be read; an unexpected failure keeps its type, for the server log
	 */
	private function page(FileSearch $search, bool $active, callable $read): FileSearchPage {
		try {
			return NodeAccess::run($read);
		} catch (StorageNotAvailableException) {
			$refusal = SearchMessages::filesUnavailable();
		} catch (ToolFailure $failure) {
			$refusal = $failure->getMessage();
		}
		throw SearchReport::refusal(SearchReport::FILES_FAILED, $refusal, $search->path, $active);
	}

	/** @param FileSearch $search the search @param array<string,mixed> $report what was searched @param list<array<string,mixed>> $entries admitted entries @return array<string,mixed> the report and the files, with the browser data beside them */
	private function answer(FileSearch $search, array $report, array $entries): array {
		return FilesBrowserResult::render($report + ['files' => FilesBrowserResult::textEntries($entries)], $entries, ['kind' => 'search', 'query' => $search->query]);
	}
}
