<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/**
 * One cost model for a whole cell edit, from the call to the JSON of its answer: everything the edit holds at the same
 * time is weighed in bytes of resident memory and summed, before the worksheet becomes a tree and again for the sheet
 * it would write. libxml allocates outside memory_limit, so the ceilings of each part alone ({@see XlsxSheetSize},
 * {@see XlsxPartBudget}) do not bound the process; this sum does.
 *
 * Held through the whole call: the workbook file and the package rewritten from it (each stored byte about two), the
 * values of the call parsed, checked, written into the tree and serialized (about twelve per byte), the plan or receipt
 * of each cell (bounded previews, {@see XlsxCellShown}), the table and relationship parts at their own ceilings and the
 * workbook part by its bytes and nodes. Then the larger of two moments that never overlap: the shared strings read for
 * the edited cells beside the worksheet text, or the worksheet tree (about four per byte of the part and 200 per node).
 *
 * Weights measured as the peak resident set size of one whole call (handler, write, read back, JSON of the answer;
 * macOS, PHP 8.5, memory_limit 128M, the workbook read from a file written by another process): the process starts at
 * about 36 MiB, so a cost of {@see self::MAX_COST} keeps the worst admitted call near 112 MiB, a margin under 120 MiB.
 */
final class XlsxEditBudget {
	/** Most weighted bytes one edit may hold at once. */
	public const MAX_COST = 76 * 1024 * 1024;
	/** Resident bytes per stored byte of the workbook file: the file and the package rewritten from it. */
	public const PACKAGE_WEIGHT = 2;
	/** Resident bytes per byte of the values of the call: parsed, checked, written, serialized and shown. */
	public const INPUT_WEIGHT = 12;
	/** Resident bytes of the plan or receipt of one cell: its previews, encoded twice (text and structured content). */
	public const CELL_OUTPUT = 8 * 1024;
	/**
	 * Resident bytes of the table and relationship parts the edit reads, each within {@see XlsxPartBudget}: the
	 * relationships are held as lists and the tables are read one at a time, so a sheet of 60 tables at their ceilings
	 * costs about what one does (measured 6.3 MiB with relationships at theirs). The workbook part, which becomes a tree,
	 * weighs by its own bytes and nodes ({@see self::withWorkbook()}).
	 */
	public const PARTS = 10 * 1024 * 1024;
	/** Resident bytes per byte of the worksheet part, as text and as the tree built from it. */
	public const SHEET_BYTE_WEIGHT = 4;
	/** Resident bytes per node of the worksheet tree: element, attribute, text, comment or whitespace. */
	public const NODE_WEIGHT = 200;
	/** Resident bytes per byte of the shared strings part, read by streaming for the edited cells. */
	public const SHARED_WEIGHT = 3;

	/** @param int $held weighted bytes held through the whole call */
	private function __construct(private int $held) {
	}

	/**
	 * @param int $package bytes of the stored workbook file
	 * @param list<array{0:XlsxCellRef,1:XlsxCellValue}> $cells the cells of the call and their values
	 * @return self the budget of that call
	 */
	public static function of(int $package, array $cells): self {
		$input = 0;
		foreach ($cells as [$ref, $value]) {
			$input += strlen($ref->a1()) + $value->bytes();
		}
		return new self(self::PACKAGE_WEIGHT * $package + self::INPUT_WEIGHT * $input + self::CELL_OUTPUT * count($cells) + self::PARTS);
	}

	/**
	 * The workbook part is held as text through the call and as a tree for the calcPr change; that tree is built after the
	 * worksheet tree is released, but it is weighed with everything else so that no moment is left out (a workbook at its
	 * node ceiling measured about 15 MiB).
	 *
	 * @param int $bytes bytes of the workbook part
	 * @param int $nodes its nodes, as {@see XlsxPartBudget} counts them
	 * @return self the budget with the workbook weighed in
	 */
	public function withWorkbook(int $bytes, int $nodes): self {
		return new self($this->held + self::SHEET_BYTE_WEIGHT * $bytes + self::NODE_WEIGHT * $nodes);
	}

	/**
	 * @param int $sheetBytes bytes of the worksheet part
	 * @param int $nodes nodes of its tree, as {@see XlsxSheetSize} counts them
	 * @param int $sharedBytes bytes of the shared strings part read for the edited cells, 0 when none is read
	 * @return int the weighted bytes of the whole call
	 */
	public function cost(int $sheetBytes, int $nodes, int $sharedBytes): int {
		return $this->held + max($sheetBytes + self::SHARED_WEIGHT * $sharedBytes, self::SHEET_BYTE_WEIGHT * $sheetBytes + self::NODE_WEIGHT * $nodes);
	}

	/**
	 * @param int $sheetBytes bytes of the worksheet part, as stored or as the edit would write it
	 * @param int $nodes nodes of its tree
	 * @param int $sharedBytes bytes of the shared strings part read, 0 when none is read
	 * @param string $name the sheet name, for the refusal
	 * @throws XlsxRefusal when the call would hold more than {@see self::MAX_COST}
	 */
	public function assertFits(int $sheetBytes, int $nodes, int $sharedBytes, string $name): void {
		if ($this->cost($sheetBytes, $nodes, $sharedBytes) > self::MAX_COST) {
			throw new XlsxRefusal(XlsxRefusal::EDIT_TOO_LARGE, $name);
		}
	}
}
