<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * The part of the spreadsheet library of the Tables app the import uses, with its names and nothing of its code. A CSV is
 * read with commas, and numbers, TRUE and FALSE become typed values as in the library; an XLSX of these tests is an archive
 * with one sheet.json: {title, rows, size?: [rows, columns], grid?: [rows, last column]}, where a cell is a scalar or {v, text?, date?, formula?}.
 */
namespace OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet {
	class Spreadsheet {
		public static int $open = 0;
		public function __construct(private Worksheet\Worksheet $sheet) {
			self::$open++;
		}
		public function getActiveSheet(): Worksheet\Worksheet {
			return $this->sheet;
		}
		public function disconnectWorksheets(): void {
			self::$open--;
		}
	}
	class IOFactory {
		public static function createReaderForFile(string $filename, ?array $readers = null, array $mergeArray = []): Reader\BaseReader {
			if (!str_ends_with($filename, '.xlsx')) {
				return new Reader\Csv();
			}
			return (new \ZipArchive())->open($filename, \ZipArchive::RDONLY) === true ? new Reader\Xlsx() : throw new \RuntimeException('no reader');
		}
	}
}

namespace OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Reader {
	use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\{Spreadsheet, Worksheet\Worksheet};

	abstract class BaseReader {
		/** @return array{title:string, rows:list<list<mixed>>, size?:array{int, int}, grid?:array{int, string}} */
		abstract protected function data(string $filename): array;
		public function load(string $filename, int $flags = 0): Spreadsheet {
			$data = $this->data($filename);
			return new Spreadsheet(new Worksheet($data['title'], $data['rows'], $data['grid'] ?? null));
		}
		public function listWorksheetInfo(string $filename): array {
			$data = $this->data($filename);
			[$rows, $columns] = $data['size'] ?? [count($data['rows']), max([0, ...array_map('count', $data['rows'])])];
			return [['totalRows' => $rows, 'totalColumns' => $columns]];
		}
	}
	class Csv extends BaseReader {
		public function getDelimiter(): ?string {
			return ',';
		}
		protected function data(string $filename): array {
			$rows = [];
			foreach (explode("\n", rtrim((string)file_get_contents($filename), "\n")) as $line) {
				$rows[] = array_map(static fn (?string $text): mixed => match (true) {
					$text === null || $text === '' => null,
					in_array(strtolower($text), ['true', 'false'], true) => strtolower($text) === 'true',
					is_numeric($text) && preg_match('/^0\d/', $text) !== 1 => $text + 0,
					default => $text,
				}, str_getcsv($line, ',', '"', ''));
			}
			return ['title' => 'Worksheet', 'rows' => $rows];
		}
	}
	class Xlsx extends BaseReader {
		protected function data(string $filename): array {
			$zip = new \ZipArchive();
			$zip->open($filename, \ZipArchive::RDONLY);
			$json = (string)$zip->getFromName('sheet.json');
			$zip->close();
			return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		}
	}
}

namespace OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Worksheet {
	use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Cell\Cell;

	class Worksheet {
		public function __construct(private string $title, private array $rows, private ?array $grid = null) {
		}
		public function getHighestRow(?string $column = null): int {
			return $this->grid[0] ?? max(1, count($this->rows));
		}
		public function getHighestColumn(int|string|null $row = null): string {
			return $this->grid[1] ?? chr(64 + min(26, max([1, ...array_map('count', $this->rows)])));
		}
		public function getTitle(): string {
			return $this->title;
		}
		public function getRowIterator(int $startRow = 1, ?int $endRow = null): \Iterator {
			$width = max([1, ...array_map('count', $this->rows)]);
			foreach ($this->rows as $index => $row) {
				yield $index + 1 => new Row($index + 1, array_pad($row, $width, null));
			}
		}
	}
	class Row {
		public function __construct(private int $index, private array $cells) {
		}
		public function getRowIndex(): int {
			return $this->index;
		}
		public function getCellIterator(string $startColumn = 'A', ?string $endColumn = null, bool $iterateOnlyExistingCells = false): RowCellIterator {
			return new RowCellIterator(array_map(static fn (mixed $cell): ?Cell => $cell === null ? null : new Cell($cell), $this->cells));
		}
	}
	class RowCellIterator extends \ArrayIterator {
		public function setIterateOnlyExistingCells(bool $value): void {
		}
	}
}

namespace OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Cell {
	class Coordinate {
		public static function columnIndexFromString(?string $columnAddress): int {
			return array_reduce(str_split((string)$columnAddress), static fn (int $number, string $letter): int => $number * 26 + ord($letter) - 64, 0);
		}
	}
	class Cell {
		private array $data;
		public function __construct(mixed $data) {
			$this->data = is_array($data) ? $data : ['v' => $data];
		}
		public function getValue(): mixed {
			return $this->data['v'];
		}
		public function getDataType(): string {
			return ($this->data['formula'] ?? false) || is_string($this->data['v']) && str_starts_with($this->data['v'], '=') ? 'f' : 's';
		}
		public function isDate(): bool {
			return $this->data['date'] ?? false;
		}
		public function getFormattedValue(): string {
			if ($this->getDataType() === 'f') {
				throw new \LogicException('a formula must never be calculated');
			}
			$value = $this->data['v'];
			return $this->data['text'] ?? (is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : (string)$value);
		}
	}
}

namespace OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Shared {
	use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Cell\Cell;

	class Date {
		public static function isDateTime(Cell $cell, mixed $value = null, bool $dateWithoutTimeOkay = true): bool {
			return $cell->isDate();
		}
		public static function excelToDateTimeObject(float|int $excelTimestamp, \DateTimeZone|string|null $timeZone = null, ?int $calendar = null): \DateTime {
			return (new \DateTime('1899-12-30 00:00:00', new \DateTimeZone('UTC')))->modify('+' . round($excelTimestamp * 86400) . ' seconds');
		}
		public static function roundMicroseconds(\DateTime $dti): void {
		}
	}

	class StringHelper {
		/** As in the library: what iconv cannot read is left out. */
		public static function convertEncoding(string $textValue, string $to, string $from, ?string $options = null): string {
			$result = @iconv($from, $to . ($options ?? '//IGNORE'), $textValue);
			return $result !== false ? $result : (string)mb_convert_encoding($textValue, $to, $from);
		}
	}
}
