<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

/** The sheet Tables will import, as its own reader gives it: the first line and every line below it, down to the last one with a cell. */
final readonly class SheetData {
	/**
	 * @param string $title name of the sheet, empty for a CSV file
	 * @param list<string|null> $header text of each cell of the first line, null for a cell that is not there
	 * @param array<int, array<int, array{value:int|float|string|bool, text:string|null, formula:bool, date:bool}>> $rows by line number
	 *        of the file, then by zero-based column; `text` is what a spreadsheet shows, null when that cannot be told
	 */
	public function __construct(public string $title, public array $header, public array $rows) {
	}
}
