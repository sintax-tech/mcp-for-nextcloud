<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\XlsxCellRef as BaseRef;

/**
 * One A1 cell reference inside the grid Excel allows (columns A to XFD, rows 1 to 1048576), and the ranges
 * (`A1:C3`) a worksheet declares for merges, tables and array formulas. The letters convert through
 * {@see BaseRef}, the helper the reader of files_read uses.
 */
final class XlsxCellRef {
	/** Last column Excel allows (XFD). */
	public const MAX_COLUMN = 16384;
	/** Last row Excel allows. */
	public const MAX_ROW = 1048576;

	/**
	 * @param int $column 1-based column
	 * @param int $row 1-based row
	 */
	private function __construct(public readonly int $column, public readonly int $row) {
	}

	/**
	 * @param string $ref a plain A1 reference, letters first, without `$` or a sheet name; case is ignored
	 * @return self|null the cell, or null when it is not a reference inside the grid
	 */
	public static function parse(string $ref): ?self {
		if (preg_match('/^[A-Z]{1,3}([1-9][0-9]{0,6})$/', strtoupper($ref), $match) !== 1) {
			return null;
		}
		// The letters are converted by the reader's own helper, so reading and editing agree on every column.
		$column = (int)BaseRef::column($ref);
		$row = (int)$match[1];
		return $column > self::MAX_COLUMN || $row > self::MAX_ROW ? null : new self($column, $row);
	}

	/**
	 * @param string $range `A1:C3`, or a single `A1`
	 * @return array{0:self,1:self}|null its top-left and bottom-right cells, or null when it is not a range
	 */
	public static function range(string $range): ?array {
		$parts = explode(':', $range);
		$from = self::parse($parts[0]);
		$to = count($parts) === 2 ? self::parse($parts[1]) : (count($parts) === 1 ? $from : null);
		if ($from === null || $to === null) {
			return null;
		}
		return [new self(min($from->column, $to->column), min($from->row, $to->row)), new self(max($from->column, $to->column), max($from->row, $to->row))];
	}

	/** @return string the reference as Excel writes it */
	public function a1(): string {
		return BaseRef::ref($this->column, $this->row);
	}

	/**
	 * @param array{0:self,1:self} $range top-left and bottom-right
	 * @return bool whether this cell lies inside it
	 */
	public function inside(array $range): bool {
		return $this->column >= $range[0]->column && $this->column <= $range[1]->column
			&& $this->row >= $range[0]->row && $this->row <= $range[1]->row;
	}

	/**
	 * @param array{0:self,1:self}|null $range the current range, null when none
	 * @return array{0:self,1:self} the smallest range holding it and this cell
	 */
	public function widen(?array $range): array {
		if ($range === null) {
			return [$this, $this];
		}
		return [new self(min($range[0]->column, $this->column), min($range[0]->row, $this->row)),
			new self(max($range[1]->column, $this->column), max($range[1]->row, $this->row))];
	}

	/** @param int $column 1-based column @return string its letters */
	public static function letters(int $column): string {
		return rtrim(BaseRef::ref($column, 1), '1');
	}
}
