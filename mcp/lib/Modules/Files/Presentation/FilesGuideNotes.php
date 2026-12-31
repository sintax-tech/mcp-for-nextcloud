<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;
use OCA\Mcp\Mcp\Confirmation\ConfirmationAudit;
use OCA\Mcp\Mcp\Guide\ToolGuideNote;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Deletion;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;

/** Workflow guidance that describes configured backups without promising an unconditional copy. */
final class FilesGuideNotes {
	/**
	 * @return list<string|ToolGuideNote> guidance for the tool caller
	 */
	public static function notes(): array {
		return [
			'Shared files with downloads disabled still have visible metadata. Reading, previews, hashes, versions, copies and checkout links respect the share restriction. MCP refuses copying this content even within the same share. The Nextcloud setting that allows viewing without downloading still leaves MCP content delivery disabled.',
			new ToolGuideNote(['files_create', 'files_mkdir'], 'An administrator may waive confirmation for new files and folders inside a private local folder. The parent must exist. File size and extension restrictions may apply. Use confirm:false for a plan. A waived receipt identifies its policy. Prompt injection can trigger a covered write. ' . ConfirmationAudit::GUIDE),
			'When the administrator enables chat views and the client supports MCP Apps, the chat can display the same write plan with a paged card, including the before and after excerpts for text and Office edits. Ask for approval in chat and keep the fallback text available. A receipt can link to a readable file in Nextcloud.',
			'Paths are absolute inside the folder of the user calling and start at "/"; they are never relative and '
				. 'never leave the storage Nextcloud already lets that user reach.',
			'To find something, use files_search for full-text content search when available (or by file name), files_tree for the shape of a folder (depth '
				. Reorganization::MAX_DEPTH . ', ' . Reorganization::MAX_ENTRIES . ' entries) and files_list for a single '
				. 'folder. The `access` field of every entry says who owns it and what it allows; `favorite` says whether it '
				. 'is one of the user\'s own favorites, and is null when Nextcloud cannot tell (never read null as false).',
			new ToolGuideNote(['files_search'], 'files_search says in every answer what it searched: read searched_on before telling the user that a content was or was not found. '
				. 'When the user asks about the content of files, use mode "content": without full-text search it returns status full_text_search_unavailable and no results, and only then offer a search by name. '
				. 'Use path to stay inside a folder and match "prefix" or "exact" for names. While next_cursor is not null, repeat the same call with it as cursor. A null next_cursor with more_results "not_known" is no proof that nothing else exists: say that nothing else was found, or narrow the search. '
				. 'title_included=true means that a result may match by its title only. A content search covers its ' . \OCA\Mcp\Modules\Files\Searching\FileSearchCursor::LISTED . ' best matches: when truncated is true and next_cursor is null, narrow the query. inspected counts only items of the searched folder this user can see here, never what was hidden.'),
			new ToolGuideNote(['files_list'], 'files_list returns the complete directory as text when limit is omitted. Use limit (1–'
				. FilesBrowserResult::MAX_PAGE_SIZE . ') and offset to page through visible entries, folders first, then by name and ID. '
				. 'The JSON result contains path, offset, limit, entries, hasMore and nextOffset. Use nextOffset while hasMore is true. Changes to the folder can shift offsets.'),
			new ToolGuideNote(['files_list', 'files_search', 'files_tree'], 'Compatible chats can browse folders, preview images or text, and select '
				. 'a file by sending a visible chat message when the client supports it, with model context as a fallback. The browser uses the same file access checks and preview limits as the tools.', requiresChatApps: true),
			'Reorganization is the only way files change places: a copy is capped at ' . ReorganizationLimits::NODES
				. ' items and ' . intdiv(ReorganizationLimits::BYTES, 1024 ** 3) . ' GiB. Copy and move refuse if a destination becomes occupied before the write.',
			'Pass `etag` when changing what was just read: a different etag aborts the write instead of dropping '
				. 'the change someone else made in the meantime.',
			'Anything outside the personal folder is refused on a write until the user has been asked and the call '
				. 'repeats with confirm_shared: true. A calendar, a share or a file owned by somebody else is that case.',
			'files_edit, files_replace and files_checkout require files_versions. Pre-write copies follow the administrator backup setting and use the configured backup folder. files_checkout hands out short-lived links for local '
				. 'tools instead of passing the content through the model.',
			'files_edit and files_replace change text files only. Use files_checkout for any file type up to the upload '
				. 'limit (docx, xlsx, pdf, images): download, edit locally, upload the whole file back. A scanned PDF is '
				. 'regenerated by the client from what it read, never edited byte by byte.',
			'To create a NEW file generated locally (docx, xlsx, pdf, image, any type), use files_upload: confirm it, then '
				. 'send the bytes with curl -sS -T /tmp/file -X PUT -H "Content-Type: application/octet-stream" "$UPLOAD_URL" '
				. 'to the single-use uploadUrl it returns (' . (int)(CheckoutService::UPLOAD_TTL / 60) . ' minutes, the same '
				. 'limit as files_checkout). For a small text file (.md, .txt, .csv, .json, .html, .xml, .yaml) use '
				. 'files_create with the content inline, up to 1 MB. Both refuse an occupied name, including an empty file. '
				. 'The folder must already exist (files_mkdir). Creating a file, copying, moving and undoing a move require native Nextcloud file locking.',
			new ToolGuideNote(['files_read'], 'For valid UTF-8 plain text, call files_read with limit (up to 100,000 source characters). '
				. 'While has_more is true, pass next_offset as offset and the returned etag as expected_etag. '
				. 'If the file changes, start again at offset 0. Each page still uses the configured file byte limit. '
				. 'Use the page only as a portion of the file; never use a partial page to replace the entire file.'),
			'files_read and files_version_read of a PDF or image with no text return text_layer: false and a notice '
				. 'instead of an error: the file is a scan. If the Workflow OCR app is active it recognises the text in '
				. 'the background (by the administrator\'s rule) and writes it into the PDF as a new version, so read '
				. 'again later; otherwise view the page as an image with the image tools.',
			'files_read, files_version_read and nc://files read an ODS spreadsheet as text: one "## <sheet>" section per '
				. 'sheet, one line per row, cells separated by a tab, the values as Calc shows them; merged cells stay empty '
				. 'columns, a break inside a cell becomes " / ", and empty cells and rows at the end are dropped. A spreadsheet '
				. 'that expands past ' . \OCA\Mcp\Modules\Files\Extraction\OdsText::MAX_CELLS . ' cells or '
				. \OCA\Mcp\Modules\Files\Extraction\OdsText::MAX_BYTES . ' bytes of text is refused whole '
				. '(lossless_reason spreadsheet_too_large). The text is for reading: to change the file use files_checkout.',
			'They read XLSX the same way (cells show the stored value: shared and inline strings, TRUE/FALSE, and numbers as stored, '
				. 'so a date is its Excel serial number in the 1900 or 1904 date system the returned note describes, and a cell '
				. 'stored as a date (t="d") keeps its ISO date; `sheets` gives the type and the A1 range used by each sheet; a chart '
				. 'or dialog sheet, which holds no cells, is listed with its type and no range, and any other sheet kind is refused), '
				. 'and PPTX as one "## Slide N" '
				. 'section per slide in presentation order, the text of its shapes and tables, then "Notes:" with the speaker notes. An '
				. 'encrypted or password-protected document is refused (lossless_reason encrypted), and one past the package limits '
				. '(parts, size, compression) is refused whole (document_too_large). Macro-enabled DOCM, XLSM and PPTM read exactly like '
				. 'DOCX, XLSX and PPTX, by extension or MIME type: only their text, their macros are never run nor read.',
			'Text extracted from ODS, XLSX, PPTX, ODT, DOCX and PDF is neutralized: bidirectional formatting and control characters '
				. 'are removed, with tabs and line breaks kept as separators.',
			'The XML inside ODS, XLSX, PPTX, ODT and DOCX files must be UTF-8 without a DTD (no DOCTYPE or ENTITY declaration). '
				. 'A document with a DTD or in another encoding is not read (lossless_reason extraction_failed), and one with a flood '
				. 'of comments or processing instructions, or a tag past 64 KiB, is refused whole (document_too_large); ODT and DOCX '
				. 'with a DTD used to return their text with the DTD stripped. Markup compatibility (mc:Ignorable, mc:AlternateContent and '
				. 'the like) in the package relationships of DOCX, XLSX and PPTX is not supported: such a document is not read '
				. '(lossless_reason extraction_failed, with a notice saying so).',
			Deletion\DeleteMessages::tool(),
			new ToolGuideNote(['files_move_batch'], 'Use files_move_batch for several coordinated moves, with up to '
				. ReorganizationLimits::BATCH_ITEMS . ' moves and ' . ReorganizationLimits::BATCH_ITEMS . ' folders to create. '
				. 'Plan cross-storage moves and moves outside the personal folder separately. '
				. 'A conflict or denied item blocks the entire batch before any write. '
				. 'An eligible same-storage batch with a batch ID can be undone for 30 days, after a separate plan and approval. Batches with cross-storage moves cannot be undone. '
				. 'The receipt lists moves and folders already made, the failure and any moves not attempted. Check anything uncertain by reading the source and destination. '
				. 'Make a fresh plan for confirmed pending work only, without resending the whole list.'),
			new ToolGuideNote(['files_move', 'files_move_batch', 'files_undo_batch'], 'While the administrator has a tag set as “Excluded from MCP access”, a rename '
				. 'in the same directory and a single file move as usual, but a folder changes directory only when it is empty or everything inside it was checked and nothing is excluded. '
				. 'The check runs in the plan, again while Nextcloud locks the folder for the move, and once more afterwards, up to ' . ReorganizationLimits::NODES . ' items (for a batch or its undo, all folders together). '
				. 'The plan and the receipt say whether the folder was empty or clean and how many items were checked. Confirm with the plan_state of the plan: when the exclusions or the folder changed, the answer is the new plan, and a change found only while the folder is locked keeps it where it is. '
				. 'A refusal never says which condition failed, and in a batch nothing is moved. A folder with a share or storage mounted inside, or in a Team folder with advanced permissions, is refused. '
				. 'Nextcloud does not lock tags: one added during the move makes the receipt uncertain, nothing is undone, and the person should check the folder in Nextcloud. '
				. 'A server app that changes mounts while Nextcloud announces the move is outside this guarantee. '
				. 'files_undo_batch lists under uncertain the items that may already have gone back; they are never tried again, so ask the person to check them. '
				. 'Folders are still not copied, shared or deleted while a tag is excluded.'),
			'files_version_restore writes the content of a stored version back over the file, following the administrator MCP backup setting. '
				. 'The file then shows the date of the restore, not the date of the version.',
			'files_share shares a file or folder of yours with a person (with: user:<uid>) or a group (group:<gid>); '
				. 'find the id with users_search (include_groups: true for groups) and never guess it. Sharing again '
				. 'with the same recipient changes that share; the plan shows before → after, including a re-share '
				. 'right a web-made share loses. Nextcloud notifies the recipient. with: "link" is the public link of the '
				. 'file (needs the "link" permission): its password is generated by the server, never by you, and is '
				. 'shown once in the confirmed result; tell the user to save it. Confirm with the plan_state of the plan: '
				. 'when the share changed in the meantime, nothing is written and the answer is the new plan to show again.',
			'files_list_shares shows only the shares you created and only of your own files; a file you received '
				. 'cannot be re-shared here. A password is never shown, only hasPassword. A room share is a Talk '
				. 'attachment and is removed in Talk. Sharing with people or groups needs the "share" permission and '
				. 'public links the separate "link" permission, both granted by the administrator.',
			'files_unshare removes one share you created (by the shareId of files_list_shares, or by path plus '
				. 'with); the plan says who loses access, and the file itself is never touched. It cannot remove what '
				. 'somebody else shared, a share of a file you do not own or a Talk attachment, and answers "not found" '
				. 'for all of them. Confirm with the plan_state of the plan, as for files_share.',
			'files_hash computes md5 and/or sha256 (both by default) from the native file stream on every call, up to 512 MiB, with files.read. It never uses a cached checksum and '
				. 'refuses a file that changes during the read.',
			'files_office_docx_replace requires files.office_edit and files.edit. Searches body, tables, headers and footers across runs, keeping the first run formatting. Choose a numbered editable occurrence when ambiguous (maximum 100 total matches, non-overlapping); the plan highlights each occurrence in its context and lists protected matches without editable numbers. Limits: 12 MiB stored, 32 MiB expanded, 3 MiB per scanned XML part, 12 MiB of scanned XML across the document, 36 MiB for expanded package bytes plus scanned XML bytes, 240,000 weighted XML units across scanned parts and nesting depth 64. All XML node types and attributes count; use the Nextcloud editor for larger documents. Empty replacement deletes; no tabs or line breaks. Edits DOCX and DOCM. Existing macros are preserved and disclosed in the plan. Refuses ISO Strict Word documents, markup compatibility in package relationships, encrypted or signed documents, tracked changes and protected boundaries. Plan and confirm with plan_state; Files backup, native versioning, ETag, locks and shared-write protection apply. Receipt reopens the stored DOCX; check an unconfirmed edit before repeating.',
			'files_office_pptx_replace replaces one text passage inside slide shapes (and optionally speaker notes with '
				. 'notes: true) of a .pptx or .pptm presentation in presentation order, keeping the formatting of the first matched '
				. 'run and leaving layouts, masters, themes and media untouched. The plan warns when macros are preserved unchanged. '
				. 'The editor refuses Strict PowerPoint and markup compatibility in package relationships. It requires both files.office_edit '
				. 'and files.edit grants plus files_versions, refuses encrypted, digitally signed or paragraph/field-crossing '
				. 'matches. Text in tables is not editable in this version. Each slide or notes part has its own 6 MiB budget '
				. '(inflated bytes plus 16 bytes per XML event or attribute and 32 extra per comment or processing instruction). '
				. 'Editing accepts files up to 20 MiB. Above 7 MiB stored, each additional four bytes of file size reduce the per-part XML budget by one byte, down to 2.75 MiB at 20 MiB. '
				. 'Each part allows up to 55000 inline segments and 64 nesting levels. Across the search, the limits are 12 MiB of inflated XML, '
				. '48 MiB of weighted XML cost and 100000 paragraphs. Use slide to narrow the search. '
				. 'The occurrence list labels Choice and Fallback in AlternateContent. The plan warns that other variants may still show the original text. The tool '
				. 'limits find to 16 KiB, replace to 64 KiB without LF or TAB, and search to 100 occurrences, lists all occurrences when ambiguous without `occurrence`, and confirms with plan_state.',
			'files_office_xlsx_set_cells writes text, numbers or booleans into up to '
				. \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::MAX_CELLS . ' cells of one sheet of an .xlsx or .xlsm in place, '
				. 'keeping styles and every other part of the file; it needs files.office_edit and files.edit. Read the '
				. 'workbook with files_read first to find the sheet name and the cells. It never writes a formula and refuses '
				. 'a cell that holds one, a cell inside an array formula, a merged cell other than the top-left one, a '
				. 'header or totals cell of a table, a protected sheet, a sheet with a pivot table, and an encrypted, '
				. 'signed or shared (legacy) workbook. A workbook file over ' . intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit::MAX_PACKAGE_BYTES, 1024 * 1024)
				. ' MiB, images and other media included, before or after the change, is refused. A sheet over ' . intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize::MAX_BYTES, 1024 * 1024)
				. ' MiB, ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize::MAX_ROWS . ' rows, ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize::MAX_CELLS
				. ' cells, ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize::MAX_ELEMENTS . ' XML elements or '
				. \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize::MAX_NODES . ' XML nodes (attributes and text included), before or after the change, is '
				. 'refused, and so is a workbook, relationship or table part over ' . intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget::MAX_BYTES, 1024 * 1024)
				. ' MiB, ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget::MAX_ELEMENTS . ' elements or ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget::MAX_NODES
				. ' nodes, any part with more than ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget::MAX_MARKUP . ' comments or processing instructions, or shared strings over '
				. intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellReading::MAX_SHARED_PART_BYTES, 1024 * 1024) . ' MiB when a changed cell holds one: '
				. 'edit it in the Nextcloud editor. Within those ceilings, the file, the sheet and the values of the call are weighed together '
				. 'against one memory budget, and a change past it is refused: change fewer cells, write shorter values or use the Nextcloud editor. '
				. 'The plan and the receipt show each value by its first ' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellShown::MAX_PREVIEW
				. ' characters and its length; the receipt says whether each cell read back matches, without repeating the value. Dependent formulas recalculate only when the file is opened in '
				. 'Excel, LibreOffice or the Nextcloud editor. The VBA project of an .xlsm is kept byte for byte and never read or run. The write uses the files_replace safeguards '
				. '(etag, backup copy, version, confirm_shared) and the receipt reads every cell back; when it says not '
				. 'confirmed, check the file before repeating.',
			'The “Full” and “Edit and Move Across Storages” levels in Files grant files.move_across. It is off by default. Upgrading preserves existing access.',
			new ToolGuideNote(['files_import_attachment'], 'files_import_attachment saves a chat attachment as a new file. '
				. 'It needs files.import_url and files.create. An occupied destination name is refused. Creating a file requires native Nextcloud file locking.'),
			new ToolGuideNote(['files_replace_with_attachment'], 'files_replace_with_attachment writes over an existing file. '
				. 'It needs files.import_url and files.edit, with the Files pre-write copy, native versioning, locks and the same file id. '
				. 'Include the ETag from the replacement plan when confirming.'),
			new ToolGuideNote(['files_import_attachment', 'files_replace_with_attachment'],
				'Select an attachment through openai/fileParams. ChatGPT supplies `download_url` and `file_id`, with `mime_type` and `file_name` when available. '
				. 'If the download link is missing, ask the user to attach the file again in the conversation and refresh the connector. '
				. 'The refused-host message names only the exact host to allow in Settings, never the link. OpenAI serves attachments from '
				. 'files.oaiusercontent.com, sdmntprcentralus.oaiusercontent.com and oaisdmntprcentralus.blob.core.windows.net. '
				. 'The administrator must enable attachment imports, and the transport must qualify (no proxy, diagnostics event log or profiler). '
				. 'The “Full” level in Files grants files.import_url. It is off by default. Upgrading preserves existing access. The plan '
				. 'downloads nothing; the confirmed call downloads once over HTTPS from an origin the administrator allowed (files.oaiusercontent.com '
				. 'by default), with no redirect and the administrator size limit enforced while receiving. The download budget '
				. 'is 10 seconds plus one second per MiB of the configured limit, with a 120-second minimum and 540-second maximum. '
				. 'A transfer below 1 KiB/s for 20 seconds also times out. A failed download writes nothing. An expired link needs a new attachment and a new plan. '
				. 'A write that fails after it started is reported as uncertain, naming the file, and is never retried. Never repeat the download link in an answer.'),
			new ToolGuideNote(['files_upload_base64', 'files_replace_base64', 'files_download'],
				'When the client cannot run curl, a small file of any type can travel inside the call as standard base64 (padding required, no spaces, line breaks or '
				. 'data: prefix). The administrator sets the size limit, ' . intdiv(InlineTransferLimit::DEFAULT_BYTES, 1024) . ' KiB decoded by default and never above the '
				. 'checkout limit. For anything larger use files_upload for a new file and files_checkout to download or replace one: their links do not pass the content through the model.'),
			new ToolGuideNote(['files_upload_base64'], 'files_upload_base64 creates a new file with files.create and never overwrites an occupied name. '
				. 'The plan shows the decoded size, the detected type and the sha256; send the same content again with confirm: true. The receipt reads the size and hash back.'),
			new ToolGuideNote(['files_replace_base64'], 'files_replace_base64 writes over an existing file with files.edit, keeping its id, with the Files pre-write copy, native '
				. 'versioning, locks and confirm_shared of files_replace. Confirm with the etag and plan_state of the plan.'),
			new ToolGuideNote(['files_edit', 'files_replace', 'files_replace_base64'], 'The original and its copy are compared again under the file lock of Nextcloud right before the write; '
				. 'without file locking on the server the write is refused. If the server writes without running that check, the answer says the write is uncertain or could not be confirmed '
				. 'and names the copy, if one was made: check the file before repeating.'),
			new ToolGuideNote(['files_download'], 'files_download returns the exact bytes of a file with files.read, as an embedded resource with `blob` and `mimeType`, '
				. 'after its size, etag and sha256 (the same as files_hash). It refuses a file shared without download permission and a file that changes during the read.'),
		];

	}
}
