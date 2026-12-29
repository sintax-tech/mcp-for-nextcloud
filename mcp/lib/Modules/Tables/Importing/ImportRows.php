<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\ImportCellValue;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals, RowBatchMessages, RowWriteMessages, TablesText};

/**
 * What Tables will make of each line of the file: the rows it adds, the ones it leaves out and why, and the cells where it
 * keeps something else than the file shows.
 */
final class ImportRows {
	/** Most lines with any value, also in a column nothing takes, as in the immediate import of the Tables app. */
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
	/** Lines without any value, which Tables does not add. */
	public int $blank = 0;
	/** The ones among them that Tables counts as an error, for a mandatory column. */
	public int $blankErrors = 0;
	/** Lines left out that Tables does not count as an error: a zero, a no or a value in an ignored column is no data for its import. */
	public int $uncounted = 0;
	/** Lines left out because they only have values in ignored columns. */
	public int $outside = 0;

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
		$lines = array_filter($sheet->rows, static fn (array $cells): bool => array_filter($cells, static fn (array $cell): bool => $cell['value'] !== '') !== []);
		$this->blank = count($sheet->rows) - count($lines);
		if ($lines === []) {
			throw new ToolFailure(ImportRefusals::noRow());
		}
		if (count($lines) > self::MAX) {
			throw new ToolFailure(ImportRefusals::tooManyRows(count($lines)));
		}
		foreach ($sheet->rows as $line => $cells) {
			match (true) {
				!isset($lines[$line]) => $this->blankErrors += $this->isError($cells) ? 1 : 0,
				$this->hasData($cells) => $this->line($line, $cells),
				$this->hasZero($cells) => $this->leaveOut($line, $cells, ImportMessages::onlyZero()),
				default => $this->outside($line, $cells),
			};
		}
		if ($this->added === []) {
			throw new ToolFailure(ImportRefusals::nothingToAdd((int)array_key_first($this->skipped), (string)reset($this->skipped)));
		}
	}

	/** @return int lines of the file Tables decides about */
	public function total(): int {
		return count($this->added) + count($this->skipped);
	}

	/** @param array<int, array{value:mixed, ...}> $cells cells of a line @return bool whether Tables sees data in it */
	private function hasData(array $cells): bool {
		foreach (array_keys($this->matched) as $index) {
			if (!empty($cells[$index]['value'])) {
				return true;
			}
		}
		return false;
	}

	/** @param array<int, array{value:mixed, ...}> $cells cells of a line without data for Tables @return bool whether a person sees some: a zero or a no */
	private function hasZero(array $cells): bool {
		foreach (array_keys($this->matched) as $index) {
			if (in_array($cells[$index]['value'] ?? null, [0, 0.0, -0.0, '0', false], true)) {
				return true;
			}
		}
		return false;
	}

	/** @param int $line line of the file @param array<int, array{value:int|float|string|bool, text:string|null, date:bool}> $cells its cells, with values in ignored columns only */
	private function outside(int $line, array $cells): void {
		$this->outside++;
		$this->leaveOut($line, $cells, ImportMessages::onlyIgnored());
	}

	/** @param int $line line of the file @param array<int, array{value:int|float|string|bool, text:string|null, date:bool}> $cells its cells, without data for Tables @param string $reason why it does not enter */
	private function leaveOut(int $line, array $cells, string $reason): void {
		$this->skipped[$line] = $reason;
		$this->uncounted += $this->isError($cells) ? 0 : 1;
	}

	/** @param int $line line of the file @param array<int, array{value:int|float|string|bool, text:string|null, date:bool}> $cells its cells */
	private function line(int $line, array $cells): void {
		$values = $changed = $emptied = $unique = $related = [];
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
			$values[$id] = $read['value'];
			$shown = ImportedText::source($this->columns[$id], $cell);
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
		self::note($this->changed, $changed);
		self::note($this->emptied, $emptied);
	}

	/** @param array<int, array{value:int|float|string|bool, text:string|null, date:bool}> $cells cells of a line without data @return bool whether Tables counts the line as an error all the same */
	private function isError(array $cells): bool {
		foreach ($this->matched as $index => $id) {
			if (isset($cells[$index]) ? $this->values[$id]->breaks($cells[$index]) : ($this->columns[$id]['mandatory'] ?? false)) {
				return true;
			}
		}
		return false;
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
