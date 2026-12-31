<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;

/**
 * What files_search says about itself in every answer, errors included: what it searched, where, and whether there is
 * more. An answer without a next page never claims to be complete, because only a count of hidden items could tell it.
 */
final class SearchReport {
	/** Nothing was searched, or the search failed. */
	public const NONE = 'none';
	/** The folder is missing, hidden from MCP, not readable or not a folder. */
	public const FOLDER_UNAVAILABLE = 'folder_unavailable';
	/** The cursor does not open or belongs to another search. */
	public const INVALID_CURSOR = 'invalid_cursor';
	/** The server has no active full-text search. */
	public const UNAVAILABLE = 'full_text_search_unavailable';
	/** The files could not be read. */
	public const FILES_FAILED = 'search_failed';
	/** The full-text search is active and failed. */
	public const FAILED = 'full_text_search_failed';

	/** @param FileSearch $search the search @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @return array<string, mixed> report of a search by content */
	public static function content(FileSearch $search, FileSearchPage $page, ?string $cursor): array {
		return ['search_mode' => 'content', 'full_text_active' => true, 'searched_on' => $page->content ? 'content' : 'title', 'title_included' => $page->title]
			+ self::common($search->path, $page, $cursor, 'excludes_listed_files');
	}

	/** @param FileSearch $search the search @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @param bool $active whether the content could have been searched @param string|null $notice why names were searched instead of the content @return array<string, mixed> report of a search by name */
	public static function name(FileSearch $search, FileSearchPage $page, ?string $cursor, bool $active, ?string $notice): array {
		return ['search_mode' => 'name_only', 'full_text_active' => $active] + ($notice === null ? [] : ['notice' => $notice])
			+ ['searched_on' => 'name', 'match' => $search->match] + self::common($search->path, $page, $cursor, 'by_file_id');
	}

	/**
	 * @param string $status why nothing was searched, one of the constants above
	 * @param string $message the refusal for the person, the same for a hidden folder and a missing one
	 * @param string $path the folder the caller asked for
	 * @param bool $active whether the full-text search is active
	 * @return ToolFailure the refusal, whose text is the whole report without results
	 */
	public static function refusal(string $status, string $message, string $path, bool $active): ToolFailure {
		$report = ['status' => $status, 'message' => $message, 'full_text_active' => $active, 'searched_on' => self::NONE]
			+ ['more_results' => self::NONE] + self::common($path, new FileSearchPage([], 0, null), null, self::NONE) + ['files' => []];
		return new ToolFailure(ToolResult::json($report)['content'][0]['text']);
	}

	/** @param string $path the searched folder @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @param string $order how stable the pages are @return array<string, mixed> fields of every report */
	private static function common(string $path, FileSearchPage $page, ?string $cursor, string $order): array {
		return [
			'searched_scope' => ['path' => $path, 'shares_included' => true],
			'inspected' => $page->inspected,
			'returned' => count($page->entries),
			'truncated' => $page->truncated,
			'more_results' => $page->more ? 'yes' : 'not_known',
			'pagination' => $order,
			'next_cursor' => $cursor,
		];
	}
}
