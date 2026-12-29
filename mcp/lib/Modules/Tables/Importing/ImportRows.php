<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\ImportCellValue;
use OCA\Mcp\Modules\Tables\Presentation\{ImportRefusals, RowBatchMessages, RowWriteMessages, TablesText};

/**
 * What Tables will make of each line of the file: the rows it adds, the ones it leaves out and why, and the cells where it
 * keeps something else than the file shows.
 */
final class ImportRows {
	/** Most lines with data, as in the immediate import of the Tables app. */
	public const MAX = 200;
	/** Differences shown for each column. */
	private const EXAMPLES = 3;

	/** @var array<int, array<int, mixed>> values Tables keeps, by line and column id */
	public array $added = [];
	/** @var array<int, array<int, string>> labels the file gives for related rows, by line and column id: Tables keeps the row they lead to */
	public array $related = [];
	/** @var array<int, string> why Tables leaves a line out, by line */
	public array $skipped = [];
	/** @var array<int, array{count:int, examples:list<array{line:int, file:string, stored:string}>}> cells kept with another value, by column id */
	public array $changed = [];
	/** @var array<int, array{count:int, examples:list<array{line:int, file:string}>}> cells left empty because Tables cannot read them, by column id */
	public array $emptied = [];
	/** Cells with a formula in the lines that enter. */
	public int $formulas = 0;
	/** Lines without data, which Tables does not add. */
	public int $blank = 0;
	/** The ones among them that Tables counts as an error, for a mandatory column. */
	public int $blankErrors = 0;

	/** @var array<string, int> line of each value given to a column that takes it only once */
	private array $unique = [];

	/**
	 * @param SheetData $sheet sheet to import
	 * @param array<int, int> $matched column id by position in the file
	 * @param array<int, array<string, mixed>> $columns columns of the table, by id
	 * @param array<int, ImportCellValue> $values what Tables makes of a cell, by column id
	 * @throws ToolFailure when there is nothing to import, or too much
	 */
	public function __construct(SheetData $sheet, private array $matched, private array $columns, private array $values) {
		$lines = array_filter($sheet->rows, $this->hasData(...));
		$this->blank = count($sheet->rows) - count($lines);
		if ($lines === []) {
			throw new ToolFailure(ImportRefusals::noRow());
		}
		if (count($lines) > self::MAX) {
			throw new ToolFailure(ImportRefusals::tooManyRows(count($lines)));
		}
		foreach ($sheet->rows as $line => $cells) {
			isset($lines[$line]) ? $this->line($line, $cells) : $this->blank($cells);
		}
		if ($this->added === []) {
			throw new ToolFailure(ImportRefusals::nothingToAdd((int)array_key_first($this->skipped), (string)reset($this->skipped)));
		}
	}

	/** @return int lines of the file Tables decides about */
	public function total(): int {
		return count($this->added) + count($this->skipped);
	}

	/** @param array<int, array{value:mixed, ...}> $cells cells of a line @return bool whether Tables sees data in it: a zero alone is none for its import */
	private function hasData(array $cells): bool {
		foreach (array_keys($this->matched) as $index) {
			if (!empty($cells[$index]['value'])) {
				return true;
			}
		}
		return false;
	}

	/** @param int $line line of the file @param array<int, array{value:int|float|string|bool, text:string|null, formula:bool, date:bool}> $cells its cells */
	private function line(int $line, array $cells): void {
		$values = $changed = $emptied = $unique = $related = [];
		$formulas = 0;
		foreach ($this->matched as $index => $id) {
			$cell = $cells[$index] ?? null;
			if ($cell === null) {
				if ($this->columns[$id]['mandatory'] ?? false) {
					$this->refuse($line, $id, RowWriteMessages::mandatoryMissing());
					return;
				}
				continue;
			}
			$read = $this->values[$id]->of($cell);
			if ($read['outcome'] === ImportCellValue::REFUSES_ROW) {
				$this->refuse($line, $id, $read['reason']);
				return;
			}
			$formulas += $cell['formula'] ? 1 : 0;
			$values[$id] = $read['value'];
			$shown = ImportedText::source($cell);
			if ($this->columns[$id]['type'] === 'relation' && !is_numeric($cell['value'])) {
				$related[$id] = ImportedText::short($shown);
			}
			if ($read['outcome'] === ImportCellValue::EMPTIED) {
				if ($shown !== '') {
					$emptied[$id] = ['line' => $line, 'file' => ImportedText::short($shown)];
				}
			} elseif (ImportedText::differs($this->columns[$id], $cell, $read['value'])) {
				$changed[$id] = ['line' => $line, 'file' => ImportedText::short($shown), 'stored' => ImportedText::short(ImportedText::stored($this->columns[$id], $read['value']))];
			}
			if (($this->columns[$id]['textUnique'] ?? false) && is_string($read['value'])) {
				$key = $id . ':' . $read['value'];
				if (isset($this->unique[$key])) {
					$this->refuse($line, $id, RowBatchMessages::valueTaken());
					return;
				}
				$unique[$key] = $line;
			}
		}
		$this->added[$line] = $values;
		$this->related[$line] = $related;
		$this->unique += $unique;
		$this->formulas += $formulas;
		self::note($this->changed, $changed);
		self::note($this->emptied, $emptied);
	}

	/** @param array<int, array{value:int|float|string|bool, text:string|null, formula:bool, date:bool}> $cells cells of a line without data, a zero at most */
	private function blank(array $cells): void {
		foreach ($this->matched as $index => $id) {
			if (isset($cells[$index]) ? $this->values[$id]->of($cells[$index])['outcome'] === ImportCellValue::REFUSES_ROW : ($this->columns[$id]['mandatory'] ?? false)) {
				$this->blankErrors++;
				return;
			}
		}
	}

	/** @param int $line line @param int $id column @param string $reason why it is left out */
	private function refuse(int $line, int $id, string $reason): void {
		$this->skipped[$line] = TablesText::display($this->columns[$id]['title']) . ': ' . $reason;
	}

	/** @param array<int, array{count:int, examples:list<array<string, mixed>>}> $notes by column @param array<int, array<string, mixed>> $cells of one line */
	private static function note(array &$notes, array $cells): void {
		foreach ($cells as $id => $cell) {
			$notes[$id] ??= ['count' => 0, 'examples' => []];
			$notes[$id]['count']++;
			if (count($notes[$id]['examples']) < self::EXAMPLES) {
				$notes[$id]['examples'][] = $cell;
			}
		}
	}
}
