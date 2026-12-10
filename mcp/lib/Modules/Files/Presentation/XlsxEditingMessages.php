<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxRefusal;

/** Tool description, parameter descriptions, refusals and notes of files_office_xlsx_set_cells. */
final class XlsxEditingMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of files_office_xlsx_set_cells */
	public static function tool(): string {
		return 'Write values into cells of one sheet of an existing .xlsx or .xlsm workbook in place, keeping every other part of the '
			. 'file byte for byte. cells maps A1 references to a text, a number or a boolean (at most ' . XlsxCellInput::MAX_CELLS
			. ' cells per call). The cell style is kept; text is stored as an inline string. Formulas are never written: a cell '
			. 'holding a formula is refused, and dependent formulas are recalculated only when the file is next opened in '
			. 'Excel, LibreOffice or the Nextcloud editor. The plan shows each cell before and after; repeat with confirm: true. '
			. 'Requires files.office_edit and files.edit.';
	}

	/** @return string description of the path parameter */
	public static function path(): string {
		return 'Path of the .xlsx or .xlsm file, relative to the user folder (e.g. /Finance/budget.xlsx).';
	}

	/** @return string description of the sheet parameter */
	public static function sheet(): string {
		return 'Name of the worksheet, as files_read shows it after "## " (case is ignored when only one sheet matches).';
	}

	/** @return string description of the cells parameter */
	public static function cells(): string {
		return 'Cells to write: {"A1": "text", "B2": 12.5, "C3": true}. Plain A1 references only (no $ or sheet name); '
			. 'each cell once. A string is written as text even when it looks like a number or starts with "=".';
	}

	/** @param int $max most cells per call @return string refusal of an empty or oversized cells map */
	public static function tooManyCells(int $max): string {
		return Translator::t('Give between 1 and %s cells per call.', [(string)$max]);
	}

	/** @return string refusal of a key that is not a plain A1 reference */
	public static function invalidReference(): string {
		return Translator::t('Every cell must be a plain A1 reference inside the sheet grid, such as B2 (no $ and no sheet name).');
	}

	/** @param string $cell the cell @return string refusal of a cell named twice */
	public static function repeatedCell(string $cell): string {
		return Translator::t('Cell %s is named more than once.', [$cell]);
	}

	/**
	 * @param string $cell the cell
	 * @param int $max most characters in a cell
	 * @return string refusal of a value that is not text, a finite number or a boolean
	 */
	public static function invalidValue(string $cell, int $max): string {
		return Translator::t('The value of %1$s must be text of at most %2$s characters, a finite number or true/false.', [$cell, (string)$max]);
	}

	/** @param int $max most bytes per call @return string refusal of too much text in one call */
	public static function tooMuchText(int $max): string {
		return Translator::t('The values add up to more than %s bytes; split the change into several calls.', [(string)$max]);
	}

	/** @return string refusal of a file that is not an XLSX workbook */
	public static function notXlsx(): string {
		return Translator::t('This tool edits .xlsx and .xlsm workbooks only.');
	}

	/** @param string $reason an {@see OfficeRefusal} reason @return string the refusal of the package */
	public static function package(string $reason): string {
		return match ($reason) {
			OfficeRefusal::ENCRYPTED => Translator::t('The workbook is encrypted or protected by a password; nothing was changed.'),
			OfficeRefusal::TOO_LARGE => Translator::t('The workbook is larger than the limits for editing; nothing was changed.'),
			default => Translator::t('The workbook has a structure this tool does not edit; nothing was changed.'),
		};
	}

	/**
	 * @param string $reason an {@see XlsxRefusal} reason
	 * @param string $where the cell or sheet it concerns
	 * @return string the refusal of the sheet or the cell
	 */
	public static function refusal(string $reason, string $where): string {
		$where = PlanText::inline($where, 100);
		return match ($reason) {
			XlsxRefusal::SIGNED => Translator::t('The workbook is digitally signed and editing it would invalidate the signature; nothing was changed.'),
			XlsxRefusal::SHARED_WORKBOOK => Translator::t('The workbook is a legacy shared workbook with a change history; nothing was changed.'),
			XlsxRefusal::WORKBOOK_TOO_LARGE => Translator::t('The workbook file is larger than %s MiB before or after this change, too large to edit on the server; nothing was changed. Open it in the Nextcloud editor instead.', [(string)intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit::MAX_PACKAGE_BYTES, 1024 * 1024)]),
			XlsxRefusal::STRICT => Translator::t('The workbook is saved as Strict Open XML, which this tool does not edit; nothing was changed. Save it as a regular Excel workbook or edit it in the Nextcloud editor.'),
			XlsxRefusal::NO_SHEET => Translator::t('The workbook has no worksheet with that name.'),
			XlsxRefusal::NOT_WORKSHEET => Translator::t('Sheet %s is a chart or dialog sheet, not a grid of cells.', [$where]),
			XlsxRefusal::PROTECTED => Translator::t('Sheet %s is protected; remove the protection in Excel or LibreOffice first.', [$where]),
			XlsxRefusal::PIVOT => Translator::t('Sheet %s holds a pivot table, which Excel rebuilds from its source; edit the source data instead.', [$where]),
			XlsxRefusal::FORMULA => Translator::t('Cell %s holds a formula; formulas are never written or replaced by this tool.', [$where]),
			XlsxRefusal::MERGED => Translator::t('Cell %s is inside a merged range; write to the top-left cell of the range.', [$where]),
			XlsxRefusal::TABLE => Translator::t('Cell %s is a header or totals cell of a table, whose names and totals belong to the table definition; edit the data cells only.', [$where]),
			XlsxRefusal::METADATA => Translator::t('Cell %s holds a rich value (an image or a linked data type); nothing was changed.', [$where]),
			XlsxRefusal::SHEET_TOO_LARGE => Translator::t('Sheet %s is too large to edit on the server; nothing was changed. Open it in the Nextcloud editor instead.', [$where]),
			XlsxRefusal::PART_TOO_LARGE => Translator::t('The workbook holds a part too large to edit on the server; nothing was changed. Open it in the Nextcloud editor instead.'),
			XlsxRefusal::NOT_FAITHFUL => Translator::t('The changed sheet did not hold the values asked for when it was read again; nothing was changed.'),
			XlsxRefusal::RESULT_TOO_LARGE => Translator::t('Sheet %s would become too large to edit on the server after this change; nothing was changed. Write less text or use the Nextcloud editor.', [$where]),
			XlsxRefusal::EDIT_TOO_LARGE => Translator::t('This change to sheet %s needs more memory than one edit may take on the server (the workbook, the sheet and the values together); nothing was changed. Change fewer cells, write shorter values or use the Nextcloud editor.', [$where]),
			default => Translator::t('The sheet has a layout this tool does not edit; nothing was changed.'),
		};
	}

	/** @return string the note on formulas that depend on the cells */
	public static function recalculation(): string {
		return Translator::t('Formulas that depend on these cells are recalculated only when the file is next opened in Excel, LibreOffice or the Nextcloud editor; the workbook is marked to recalculate on open.');
	}

	/** @return string the note on a workbook with macros */
	public static function macrosKept(): string {
		return Translator::t('The workbook contains macros; they are kept unchanged.');
	}

	/** @param int $count cells confirmed @return string the confirmed receipt */
	public static function confirmed(int $count): string {
		return Translator::t('%s cells written and read back from the stored file.', [(string)$count]);
	}

	/** @return string the receipt that could not be confirmed */
	public static function notConfirmed(): string {
		return Translator::t('The write could not be confirmed by reading the file back. Check the file before trying again.');
	}
}
