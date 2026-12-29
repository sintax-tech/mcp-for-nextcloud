<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCA\Tables\Errors\BadRequestError;

/**
 * What the import adds to {@see FakeTablesWriteApp}: the parsers of each column type and ImportService::importV2(), which
 * takes a file it was sent and creates row after row, in the order and with the counters of the pinned source.
 */
trait FakeTablesImport {
	/** @var \Closure(string): string|null bytes of a file sent to Tables, by name */
	public ?\Closure $files = null;

	/** @var \Closure(int): void|null runs before each line of the file, with its number, as somebody else acting meanwhile */
	public ?\Closure $beforeLine = null;

	/** @var \Closure(int, int): void|null gets the table and the id of each row as soon as it is stored, as RowAddedEvent tells them */
	public ?\Closure $rowAdded = null;

	/** Who adds the rows of an import. */
	private string $creator = 'alice';

	/** @var array<string, int> added to the numbers Tables reports */
	public array $miscount = [];

	/** @param array<string, mixed> $column column @return array<string, \Closure> parsers Tables has for it */
	private function parsers(array $column): array {
		$labels = array_column((array)($column['selectionOptions'] ?? []), 'id', 'label');
		$multi = static fn (string $text): array => array_values(array_filter(array_map(static fn (string $label): ?int => $labels[trim($label)] ?? null, explode(',', $text))));
		$date = static fn (mixed $value): bool => date_create((string)$value) !== false && date_create((string)$value)->format('Y-m-d') === $value;
		$related = $column['type'] === 'relation' ? array_map(static fn (array $row): string => (string)($row['data'][$column['customSettings']['labelColumn']] ?? ''), $this->rows[$column['customSettings']['targetId']] ?? []) : [];
		$find = static fn (mixed $value): ?int => array_search($value, $related, true) ?: (is_numeric($value) && isset($related[(int)$value]) ? (int)$value : null);
		[$accepts, $parse, $acceptsShown, $parseShown] = match ([$column['type'], $column['subtype'] ?? '']) {
			['number', ''], ['number', 'stars'] => [$ok = static fn (mixed $v): bool => !$v || (bool)floatval($v), $to = static fn (mixed $v): string => $v === null || $v === '' ? '' : (string)json_encode(floatval($v)), $ok, $to],
			['selection', ''] => [static fn (mixed $v): bool => $v === null || in_array((int)$v, $labels, true), static fn (mixed $v): string => $v === null ? '' : (string)json_encode((string)$v),
				static fn (mixed $v): bool => isset($labels[$v]), static fn (mixed $v): string => (string)json_encode($labels[$v])],
			['selection', 'multi'] => [static fn (): bool => true, static fn (mixed $v): string => (string)json_encode($v ?? []), static fn (mixed $v): bool => $multi($v) !== [], static fn (mixed $v): string => (string)json_encode($multi($v))],
			['datetime', 'date'] => [$date, static fn (mixed $v): string => (string)json_encode($date($v) ? $v : ''), $date, static fn (mixed $v): string => (string)json_encode($date($v) ? $v : '')],
			['relation', ''] => [$ok = static fn (mixed $v): bool => $v === null || $find($v) !== null, $to = static fn (mixed $v): string => $v === null ? '' : (string)json_encode($find($v)), $ok, $to],
			default => [static fn (): bool => true, json_encode(...), static fn (): bool => true, json_encode(...)],
		};
		return ['canBeParsed' => static fn (mixed $value): bool => $accepts($value), 'parseValue' => static fn (mixed $value): string => $parse($value),
			'canBeParsedDisplayValue' => static fn (mixed $value): bool => $acceptsShown($value), 'parseDisplayValue' => static fn (mixed $value): string => $parseShown($value)];
	}

	/** @return TablesDouble ImportService, new for each import */
	public function importer(): TablesDouble {
		return new TablesDouble('ImportService', ['importV2' => $this->importV2(...)], $this->journal);
	}

	/** @param array<int, array{action:string, existColumn?:array{id:int}}> $config where each column goes @return object ImportStats */
	private function importV2(string $userId, string $type, string $name, ?int $tableId, ?int $viewId, bool $create, array $config): object {
		$file = tempnam(sys_get_temp_dir(), 'tables') . '.' . pathinfo($name, PATHINFO_EXTENSION);
		file_put_contents($file, $type === 'app_file' ? ($this->files)($name) : throw new \LogicException('the file of the user must not be opened again'));
		$sheet = ('OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\IOFactory')::createReaderForFile($file)->load($file)->getActiveSheet();
		unlink($file);
		$columns = array_map(fn (array $choice): ?array => $choice['action'] === 'exist' ? $this->columns[$choice['existColumn']['id']] : null, $config);
		$stats = ['foundColumnsCount' => count(array_filter($columns)), 'matchingColumnsCount' => count(array_filter($columns)), 'createdColumnsCount' => 0,
			'insertedRowsCount' => 0, 'updatedRowsCount' => 0, 'errorsParsingCount' => 0, 'errorsCount' => 0];
		$this->creator = $userId;
		foreach ($sheet->getRowIterator(2) as $line => $row) {
			if ($line === 1) {
				continue;
			}
			if ($this->beforeLine !== null) {
				($this->beforeLine)($line);
			}
			try {
				$stats['insertedRowsCount'] += $this->importLine($row, $columns, $tableId, $userId, $stats['errorsParsingCount']) ? 1 : 0;
			} catch (\Throwable) {
				$stats['errorsCount']++;
			}
		}
		$this->creator = 'alice';
		foreach ($this->miscount as $name => $difference) {
			$stats[$name] += $difference;
		}
		return (object)$stats;
	}

	/** @param object $row line of the sheet @param array<int, array<string, mixed>|null> $columns column of each position @param int $unread cells left empty so far @return bool whether a row was added */
	private function importLine(object $row, array $columns, int $tableId, string $userId, int &$unread): bool {
		$data = [];
		$hasData = false;
		foreach ($row->getCellIterator() as $index => $cell) {
			$column = $columns[$index] ?? null;
			if ($column === null) {
				continue;
			}
			$value = $cell?->getValue();
			if ($value === null) {
				$column['mandatory'] ? throw new BadRequestError('mandatory') : null;
				continue;
			}
			$hasData = $hasData || !empty($value);
			if ($column['type'] === 'datetime') {
				$date = is_numeric($value) ? ('OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date')::excelToDateTimeObject($value) : date_create((string)$value);
				$value = $date === false ? '' : $date->format('Y-m-d');
			} elseif (($column['numberSuffix'] ?? '') === '%') {
				$value = $value * 100;
			} elseif ($column['subtype'] === 'check') {
				$value = in_array($cell->getFormattedValue(), ['TRUE', '1'], true) ? 'true' : 'false';
			}
			$parsers = $this->parsers($column);
			$parsed = '';
			$parsers['canBeParsedDisplayValue']((string)$value) ? $parsed = $parsers['parseDisplayValue']((string)$value) : $unread++;
			$value = json_decode($parsed);
			$this->validate($value, $this->column($column), $userId, $tableId, null);
			if (is_string($value) && mb_strlen($value) > ($column['textMaxLength'] ?? PHP_INT_MAX) || is_numeric($value) && ($value < ($column['numberMin'] ?? $value) || $value > ($column['numberMax'] ?? $value))
				|| $column['mandatory'] && in_array($value, [null, '', []], true)) {
				throw new BadRequestError('out of bounds');
			}
			$data[] = ['columnId' => $column['id'], 'value' => $value];
		}
		if ($hasData) {
			$this->native('OCA\\Tables\\Service\\RowService', $userId)->create($tableId, null, $data);
		}
		return $hasData;
	}
}
