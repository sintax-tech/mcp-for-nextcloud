<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;

/** Tool description, parameter descriptions and user messages of files_search. */
final class SearchMessages {
	/** @return string description of files_search */
	public static function tool(): string {
		return 'Search files by name or content in the user folder on Nextcloud. Every answer says what was searched: searched_on is "name", "content", "title" (the query itself limited the full-text search to titles) or "none" (an error: nothing was searched), '
			. 'full_text_active says whether content search is available, and searched_scope gives the folder. '
			. 'inspected counts the items of that folder this user can see and the call examined, including the one that shows another page follows. Continue with next_cursor until it is null; '
			. 'truncated=true means that the search stopped, at an error or at its ceiling, before it looked at everything. more_results "yes" means that another result was seen, "not_known" that none was, not that none exists. '
			. 'A content search covers its ' . FileSearchCursor::LISTED . ' best matches over all its pages, and no page repeats a file.';
	}

	/** @return string description of the query parameter */
	public static function query(): string {
		return 'Search query to find in file names or content.';
	}

	/** @return string description of the limit parameter */
	public static function limit(): string {
		return 'Maximum number of results to return (1-100, default 25).';
	}

	/** @return string description of the mode parameter */
	public static function mode(): string {
		return 'Search mode: "auto" uses full-text content search when available, falling back to name search and saying so in searched_on and notice; "name" searches only file names; '
			. '"content" searches only the content, without titles, also when the query has in:filename, and returns an error, never results by name, when full-text search is not available or cannot leave titles out, or when the query has only options such as meta: and no text to find.';
	}

	/** @return string description of the path parameter */
	public static function path(): string {
		return 'Folder to search in, with its subfolders; the whole of the user\'s files when omitted.';
	}

	/** @return string description of the match parameter */
	public static function match(): string {
		return 'How a file name matches the query, ignoring case: "substring" (default), "prefix" or "exact" (the whole name, extension included). '
			. 'Name search only: with mode "auto" it selects the name search, and mode "content" refuses it.';
	}

	/** @return string description of the cursor parameter */
	public static function cursor(): string {
		return 'The next_cursor of the previous page of the same search, with the same query, path and match; omit it for the first page.';
	}

	/** @return string rule for a name match asked of the content search */
	public static function matchNeedsNames(): string {
		return Translator::t('works only when searching by file name');
	}

	/** @return string refusal of a cursor that does not open or belongs to another search */
	public static function invalidCursor(): string {
		return Translator::t('The cursor is not valid; start again without it.');
	}

	/** @return string notice when full-text search is not available */
	public static function nameOnlyNotice(): string {
		return Translator::t('Full-text search is not available. Search was performed by file name only.');
	}

	/** @return string notice when full-text search threw an error and fell back */
	public static function fallbackNotice(): string {
		return Translator::t('Full-text search encountered an error; search was performed by file name only.');
	}

	/** @return string error of a search whose files could not be read */
	public static function filesUnavailable(): string {
		return Translator::t('Unexpected error while accessing Nextcloud.');
	}

	/** @return string error of a content search on a server without full-text search */
	public static function contentUnavailable(): string {
		return Translator::t('Full-text search is not available, so the content was not searched. An administrator needs to enable the full-text search apps for Files and index the files. You can still search by file name.');
	}

	/** @return string error of a content search that failed */
	public static function contentFailed(): string {
		return Translator::t('Full-text search encountered an error, so there are no results. Try again later or search by file name.');
	}
}
