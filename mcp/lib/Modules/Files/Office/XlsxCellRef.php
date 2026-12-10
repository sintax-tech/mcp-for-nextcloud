<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

/** A1 cell references of a worksheet: the column of a reference, and the reference of a column and a row. */
final class XlsxCellRef {
	/** Static conversions only. */
	private function __construct() {
	}

	/** @param string $ref A1 reference @return int|null its 1-based column */
	public static function column(string $ref): ?int {
		if (preg_match('/^([A-Z]{1,3})\d+$/', strtoupper($ref), $match) !== 1) {
			return null;
		}
		$column = 0;
		foreach (str_split($match[1]) as $letter) {
			$column = $column * 26 + ord($letter) - 64;
		}
		return $column;
	}

	/** @param int $column 1-based column @param int $row 1-based row @return string the A1 reference */
	public static function ref(int $column, int $row): string {
		$letters = '';
		for (; $column > 0; $column = intdiv($column - 1, 26)) {
			$letters = chr(65 + ($column - 1) % 26) . $letters;
		}
		return $letters . $row;
	}
}
