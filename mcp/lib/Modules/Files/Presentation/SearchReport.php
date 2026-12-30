<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCA\Mcp\Modules\Files\Searching\FileSearchPage;

/** What files_search says about itself in every answer: what it searched, where, and whether there is more. */
final class SearchReport {
	/** @param FileSearch $search the search @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @return array<string, mixed> report of a search by content */
	public static function content(FileSearch $search, FileSearchPage $page, ?string $cursor): array {
		return ['search_mode' => 'content', 'full_text_active' => true] + self::common($search, FileSearchCursor::CONTENT, $page, $cursor);
	}

	/** @param FileSearch $search the search @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @param bool $active whether the content could have been searched @param string|null $notice why names were searched instead of the content @return array<string, mixed> report of a search by name */
	public static function name(FileSearch $search, FileSearchPage $page, ?string $cursor, bool $active, ?string $notice): array {
		return ['search_mode' => 'name_only', 'full_text_active' => $active] + ($notice === null ? [] : ['notice' => $notice])
			+ self::common($search, FileSearchCursor::NAME, $page, $cursor);
	}

	/** @param FileSearch $search the search @param bool $failed whether the full-text search is active and failed, instead of not being active @return array<string, mixed> error of a search by content that did not run, with no results */
	public static function refused(FileSearch $search, bool $failed): array {
		return ['status' => $failed ? 'full_text_search_failed' : 'full_text_search_unavailable',
			'message' => $failed ? SearchMessages::contentFailed() : SearchMessages::contentUnavailable(), 'full_text_active' => $failed]
			+ self::common($search, FileSearchCursor::CONTENT, new FileSearchPage([], 0, null), null) + ['files' => []];
	}

	/** @param FileSearch $search the search @param string $backend what was searched @param FileSearchPage $page its page @param string|null $cursor sealed cursor of the next one @return array<string, mixed> fields of every report */
	private static function common(FileSearch $search, string $backend, FileSearchPage $page, ?string $cursor): array {
		return ['searched_on' => $backend] + ($backend === FileSearchCursor::NAME ? ['match' => $search->match] : []) + [
			'searched_scope' => ['path' => $search->path, 'shares_included' => true],
			'inspected' => $page->inspected,
			'returned' => count($page->entries),
			'truncated' => $page->truncated,
			'next_cursor' => $cursor,
		];
	}
}
