<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/**
 * A cell edit this app refuses on purpose, before any plan: the reason is a stable code, the cell (or sheet) is what
 * the caller named, so the answer can say which one without reading anything else.
 */
final class XlsxRefusal extends \RuntimeException {
	/** The workbook file is larger than {@see XlsxWorkbookEdit::MAX_PACKAGE_BYTES}, before or after the edit. */
	public const WORKBOOK_TOO_LARGE = 'workbook_too_large';
	/** The workbook carries a digital signature, which any edit would invalidate. */
	public const SIGNED = 'signed';
	/** The workbook is a legacy shared workbook with a revision log this editor would leave inconsistent. */
	public const SHARED_WORKBOOK = 'shared_workbook';
	/** The workbook is saved in Strict Open XML, which this editor does not write. */
	public const STRICT = 'strict';
	/** No sheet of that name in the workbook. */
	public const NO_SHEET = 'no_sheet';
	/** The sheet is a chart sheet or a dialog sheet, not a grid of cells. */
	public const NOT_WORKSHEET = 'not_worksheet';
	/** The sheet is protected. */
	public const PROTECTED = 'protected';
	/** The sheet holds a pivot table. */
	public const PIVOT = 'pivot';
	/** The cell holds a formula, or lies inside an array formula. */
	public const FORMULA = 'formula';
	/** The cell is inside a merged range and is not its top-left anchor. */
	public const MERGED = 'merged';
	/** The cell is a header or totals cell of a table. */
	public const TABLE = 'table';
	/** The cell carries rich value metadata (an image in the cell, a linked data type). */
	public const METADATA = 'metadata';
	/** The worksheet is laid out in a way this editor does not rewrite (rows or cells without a reference, out of order). */
	public const LAYOUT = 'layout';
	/** The worksheet passes a ceiling of {@see XlsxSheetSize}: bytes, rows, cells or elements. */
	public const SHEET_TOO_LARGE = 'sheet_too_large';
	/** A part the edit reads besides the worksheet (workbook, relationships, table, shared string) passes its ceiling. */
	public const PART_TOO_LARGE = 'part_too_large';
	/** The new worksheet, parsed again, does not hold the values asked for. */
	public const NOT_FAITHFUL = 'not_faithful';
	/** The edit would make the worksheet larger than {@see XlsxSheetSize::MAX_BYTES}. */
	public const RESULT_TOO_LARGE = 'result_too_large';
	/** The call would hold more memory than {@see XlsxEditBudget} admits: workbook, sheet and values together. */
	public const EDIT_TOO_LARGE = 'edit_too_large';

	/**
	 * @param string $reason one of the constants
	 * @param string $where the cell reference or the sheet name the refusal is about
	 */
	public function __construct(public readonly string $reason, public readonly string $where = '') {
		parent::__construct($reason);
	}
}
