<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages for Files reading. */
final class ReadingMessages {
	/** @return string description of files_list */
	public static function listTool(): string {
		return 'List files and folders from a user Nextcloud directory.';
	}

	/** @return string description of the optional directory page size */
	public static function listLimit(): string {
		return 'Entries per page. The JSON result includes path, offset, limit, entries, hasMore and nextOffset. Omit limit for the complete directory as a JSON list.';
	}

	/** @return string description of the directory page offset */
	public static function listOffset(): string {
		return 'Visible entries to skip when limit is set. Use nextOffset from the JSON result while hasMore is true.';
	}

	/** @return string description of files_search */
	public static function searchTool(): string {
		return 'Search files by name or content in the user folder on Nextcloud.';
	}

	/** @return string description of files_read */
	public static function readTool(): string {
		return 'Read the text of a file from Nextcloud (plain text/markdown directly; PDF/DOCX/DOCM/ODT via text extraction; ODS, XLSX and XLSM spreadsheets '
			. 'as one "## sheet" section per sheet, one line per row and tab-separated cells; PPTX and PPTM as one "## Slide N" section per slide with its '
			. 'notes; macros are never run nor read). '
			. 'The single content text block contains only file text; metadata is in structuredContent. '
			. 'When truncated=true, never overwrite the whole file with files_edit; use files_replace for a snippet change over the stored bytes or files_checkout. '
			. 'Text is byte-for-byte identical to the corresponding file text only when lossless=true. '
			. 'When lossless=false, do not write the whole text back with files_edit; use files_checkout for arbitrary bytes. '
			. 'For valid UTF-8 plain text, set limit to read a page and continue with next_offset as offset plus the returned etag as expected_etag. '
			. 'Stop when has_more=false. A partial page is never a full file; never use it for whole-file replacement. Offsets refer to source Unicode characters, before any hidden-character markers are applied. The existing byte limit still applies.';
	}

	/** @return string description of files_tree */
	public static function treeTool(): string {
		return 'List the file tree of a folder, with the owner of each item and capacity limits. '
			. 'Use to plan a reorganization without one call per folder. Enforces depth and entry '
			. 'limits, and warns when truncated.';
	}

	/** @return string description of files_read_comments */
	public static function readCommentsTool(): string {
		return 'Read the comments of a file or folder, newest first, as Nextcloud\'s own comments service shows them. '
			. 'Reading never marks comments as read. Page with offset; comments added between calls shift later pages.';
	}

	/** @return string description of the comment page size parameter */
	public static function commentsLimit(): string {
		return 'Comments per page, newest first.';
	}

	/** @return string description of the comment offset parameter */
	public static function commentsOffset(): string {
		return 'Comments to skip from the newest; use next_offset of the previous page.';
	}

	/** @return string description of the search query parameter */
	public static function searchQuery(): string {
		return 'Search query to find in file names or content.';
	}

	/** @return string description of the search limit parameter */
	public static function searchLimit(): string {
		return 'Maximum number of results to return (1-100, default 25).';
	}

	/** @return string description of the search mode parameter */
	public static function searchMode(): string {
		return 'Search mode: "auto" uses full-text content search when available, falling back to name search; "name" searches only file names.';
	}

	/** @return string notice when full-text search is not available */
	public static function searchNameOnlyNotice(): string {
		return Translator::t('Full-text search is not available. Search was performed by file name only.');
	}

	/** @return string notice when full-text search threw an error and fell back */
	public static function searchFallbackNotice(): string {
		return Translator::t('Full-text search encountered an error; search was performed by file name only.');
	}

	/** @return string the file could not be opened */
	public static function openFailed(): string {
		return Translator::t('Could not open file.');
	}

	/** @return string the file could not be read */
	public static function readFailed(): string {
		return Translator::t('Could not read file.');
	}

	/** @return string an unsupported format for text extraction */
	public static function unsupportedFormat(): string {
		return Translator::t('Unsupported file format for text extraction.');
	}

	/**
	 * @param int $limit read limit in bytes
	 * @return string a file over the read limit
	 */
	public static function readTooLarge(int $limit): string {
		return Translator::t('File exceeds the read limit of %s bytes.', [(string)$limit]);
	}

	/**
	 * @param string $name file name
	 * @return string a corrupt document whose text could not be extracted
	 */
	public static function notExtracted(string $name): string {
		return Translator::t('[could not extract text from %s]', [$name]);
	}

	/** @return string whole-spreadsheet refusal when either extraction ceiling is exceeded */
	public static function spreadsheetTooLarge(): string {
		return Translator::t('The spreadsheet is too large to extract as text.');
	}

	/** @return string refusal of an encrypted or password-protected Office document */
	public static function documentEncrypted(): string {
		return Translator::t('The document is protected by a password or encrypted, so its text cannot be read.');
	}

	/** @return string refusal of an Office document whose relationship parts use markup compatibility (not supported) */
	public static function documentCompatibility(): string {
		return Translator::t('The document uses markup compatibility extensions in its package relationships, which are not supported, so its text was not extracted. No part of it is shown.');
	}

	/** @return string refusal of an Office document past the size limits of a package */
	public static function documentTooLarge(): string {
		return Translator::t('The document is larger than the limits for reading it (parts, size or compression), so its text was not extracted. No part of it is shown.');
	}

	/** @return string appends to text cut by files_read */
	public static function textTruncated(): string {
		return Translator::t('[content truncated]');
	}

	/** @return string refusal of an unbound continuation */
	public static function pageNeedsEtag(): string {
		return Translator::t('A continuation requires expected_etag from the preceding page.');
	}

	/** @return string retry guidance when the revision has changed */
	public static function pageRevisionChanged(): string {
		return Translator::t('The file changed. Start again from the first page (offset 0).');
	}

	/** @return string fallback guidance when the stored size differs from the readable bytes */
	public static function pageSizeMismatch(): string {
		return Translator::t('The file size could not be verified. Try files_read without pagination or use files_checkout.');
	}

	/** @return string refusal when storage does not provide a usable revision */
	public static function pageNeedsRevision(): string {
		return Translator::t('The file has no usable ETag; pagination is unavailable.');
	}

	/** @return string refusal for document extraction or invalid UTF-8 */
	public static function pageNeedsText(): string {
		return Translator::t('Pagination is supported only for valid UTF-8 plain text files.');
	}

	/** @return string refusal of an invalid Unicode page range */
	public static function invalidPageRange(): string {
		return Translator::t('Invalid text page range.');
	}
}
