<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Importing\{ImportColumns, SheetData};
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use OCP\ITempManager;

/**
 * Reads a CSV or XLSX file with the spreadsheet library Tables carries, the one its import uses, so the plan and the
 * import read the same sheet and the same values. The size of the file, of what an XLSX expands to and of its sheets
 * is checked before the library builds a single cell, and the grid Tables would go through before one is read. A sheet
 * that could take too much of the memory the process has left is refused as well. No formula is ever calculated: Tables calculates
 * some of them during the import, so a file with one is refused.
 */
final class SheetReader {
	/** Largest file, in bytes. */
	public const MAX_BYTES = 2 * 1024 * 1024;

	private const FACTORY = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\IOFactory';
	private const COORDINATES = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Coordinate';
	/** DataType::TYPE_FORMULA. */
	private const FORMULA = 'f';
	private const DATES = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date';
	/** @var array<string, string> the reader Tables must choose for each accepted extension */
	private const READERS = ['csv' => 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv', 'xlsx' => 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx'];
	/** Bytes the code of the library itself needs. */
	private const LIBRARY = 16 * 1024 * 1024;
	/**
	 * How much more than its own text a CSV weighs while the library reads it. In UTF-16 it holds the file, the text it makes of
	 * it, which is up to half as long again, the stream it reads that from, and a line and its cells, which can be all of it.
	 */
	private const CSV_COPIES = 4;
	/** Bytes the library needs for each byte of a line while it looks for the delimiter: it makes a list of its characters. */
	private const CSV_LINE = 48;
	/** Bytes the library may read again for line breaks within quotes, which takes it about a second. */
	private const CSV_AGAIN = 1_000_000_000;
	/** Columns of a sheet, and what may separate the ones of a CSV. */
	private const MAX_COLUMNS = 16_384;
	private const DELIMITERS = [',', ';', "\t", '|'];
	/** Marks a text file may start with, by which the library knows its encoding. */
	private const ENCODING_MARKS = ["\xEF\xBB\xBF", "\xFF\xFE", "\xFE\xFF", "\x00\x00\xFE\xFF"];

	/** @param ITempManager $temp temporary files of the server @param SheetMemory $memory memory the process has left */
	public function __construct(private ITempManager $temp, private SheetMemory $memory) {
	}

	/** @param string $name file name @return bool whether the extension is one of the two accepted */
	public static function accepts(string $name): bool {
		return isset(self::READERS[self::extension($name)]);
	}

	/**
	 * What is known before a byte is read: whether the memory is enough to find out what the file is. Call it before the file is
	 * loaded, since a process without room for that ends without an answer.
	 *
	 * @param string $name file name, with its extension
	 * @param int $bytes size of the file
	 * @return void
	 * @throws ToolFailure when it is not
	 */
	public function assertRoom(string $name, int $bytes): void {
		$this->memory->assertRoom(0, 0, $bytes * (self::extension($name) === 'csv' ? self::CSV_COPIES : 1), self::LIBRARY);
	}

	/**
	 * @param string $name file name, with its extension
	 * @param string $content bytes of the file
	 * @return SheetData the sheet that was open when the file was saved, which is the one Tables imports
	 * @throws ToolFailure when the file is no readable CSV or XLSX, or is over a limit
	 */
	public function read(string $name, string $content): SheetData {
		$extension = self::extension($name);
		if (!self::accepts($name)) {
			throw new ToolFailure(ImportRefusals::type());
		}
		if (strlen($content) > self::MAX_BYTES) {
			throw new ToolFailure(ImportRefusals::tooLarge());
		}
		$this->assertRoom($name, strlen($content));
		if ($extension === 'csv') {
			self::assertText($content);
			[$line, $again] = CsvText::effort($content);
			$this->memory->assertRoom(0, 0, strlen($content) * self::CSV_COPIES, self::LIBRARY + $line * self::CSV_LINE);
			if ($again > self::CSV_AGAIN) {
				throw new ToolFailure(ImportRefusals::unreadable());
			}
		}
		$path = $this->temp->getTemporaryFile('.' . $extension);
		if ($path === false) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		try {
			if (file_put_contents($path, $content) !== strlen($content)) {
				throw new ToolFailure(ImportRefusals::unreadable());
			}
			return $this->open($path, $extension, $content);
		} catch (ToolFailure $refusal) {
			throw $refusal;
		} catch (\Throwable $failure) {
			throw new ToolFailure(ImportRefusals::unreadable(), 0, $failure);
		} finally {
			@unlink($path);
		}
	}

	/** @param string $path temporary copy @param string $extension its accepted extension @param string $content its bytes @return SheetData the sheet */
	private function open(string $path, string $extension, string $content): SheetData {
		$archive = $extension === 'xlsx' ? SheetArchive::check($path, $this->memory) : null;
		if ($archive !== null) {
			$this->memory->assertRoom($archive->cells, $archive->nodes, $archive->bytes, self::LIBRARY);
		}
		$reader = (self::FACTORY)::createReaderForFile($path);
		if (!is_a($reader, self::READERS[$extension])) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		$cells = 0;
		foreach ($reader->listWorksheetInfo($path) as $sheet) {
			$cells += (int)$sheet['totalRows'] * max(1, (int)$sheet['totalColumns']);
		}
		if ($cells > SheetArchive::MAX_CELLS) {
			throw new ToolFailure(ImportRefusals::tooManyCells());
		}
		$this->memory->assertRoom(max($cells, $archive->cells ?? 0), $archive->nodes ?? 0, $archive->bytes ?? self::CSV_COPIES * strlen($content), self::LIBRARY);
		$book = $reader->load($path);
		try {
			$sheet = $book->getActiveSheet();
			// Tables goes through every cell up to the last formatted column, whether it exists or not.
			$grid = (int)$sheet->getHighestRow() * (int)(self::COORDINATES)::columnIndexFromString($sheet->getHighestColumn());
			if ($grid > SheetArchive::MAX_CELLS) {
				throw new ToolFailure(ImportRefusals::tooManyCells());
			}
			$this->memory->assertRoom(max(0, $grid - $cells), 0, 0);
			$data = $extension === 'xlsx' ? self::sheet($sheet, (string)$sheet->getTitle(), [])
				: self::sheet($sheet, '', CsvText::lines($content, (string)$reader->getDelimiter()));
			// One in the open sheet was refused by now, with its cell.
			return $archive?->formula ? throw new ToolFailure(ImportRefusals::formulaElsewhere()) : $data;
		} finally {
			$book->disconnectWorksheets();
		}
	}

	/** @param object $sheet native worksheet @param string $title name shown for it @param array<int, list<string|null>> $written text of each cell by line, when the file has it @return SheetData its cells @throws ToolFailure for a formula */
	private static function sheet(object $sheet, string $title, array $written): SheetData {
		$header = [];
		$rows = [];
		foreach ($sheet->getRowIterator() as $row) {
			$line = (int)$row->getRowIndex();
			$cells = $row->getCellIterator();
			$cells->setIterateOnlyExistingCells(false);
			$column = -1;
			if ($line > 1) {
				$rows[$line] = [];
			}
			foreach ($cells as $cell) {
				$column++;
				if ($cell?->getDataType() === self::FORMULA) {
					throw new ToolFailure(ImportRefusals::formula(ImportColumns::letter($column) . $line));
				}
				$value = $cell?->getValue();
				if ($line === 1) {
					$header[] = $value === null ? null : (string)$value;
				} elseif ($value !== null) {
					$rows[$line][$column] = self::cell($cell, $value, $written[$line][$column] ?? null);
				}
			}
		}
		return new SheetData($title, $header, $rows);
	}

	/** @param object $cell native cell without a formula @param mixed $value its value @param string|null $written its text in a CSV @return array{value:int|float|string|bool, text:string|null, date:bool} */
	private static function cell(object $cell, mixed $value, ?string $written): array {
		try {
			$text = (string)$cell->getFormattedValue();
		} catch (\Throwable) {
			$text = null;
		}
		// A number of a CSV is shown by the library as it reads it, so "1.50" would already look like 1.5 here.
		if ((is_int($value) || is_float($value)) && is_numeric($written) && (float)$written === (float)$value) {
			$text = $written;
		}
		return ['value' => is_scalar($value) ? $value : (string)$value, 'text' => $text, 'date' => is_numeric($value) && (bool)(self::DATES)::isDateTime($cell)];
	}

	/** @param string $content CSV @throws ToolFailure when a line has more columns than a sheet, or Tables would read its letters wrong: without a mark it takes the text as UTF-8 */
	private static function assertText(string $content): void {
		for ($start = 0, $length = strlen($content); $start < $length; $start += $line + 1) {
			$line = strcspn($content, "\n", $start);
			if ($line >= self::MAX_COLUMNS && max(array_map(static fn (string $delimiter): int => substr_count($content, $delimiter, $start, $line), self::DELIMITERS)) >= self::MAX_COLUMNS) {
				throw new ToolFailure(ImportRefusals::tooManyCells());
			}
		}
		foreach (self::ENCODING_MARKS as $mark) {
			if (str_starts_with($content, $mark)) {
				return;
			}
		}
		if (!mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
			throw new ToolFailure(ImportRefusals::encoding());
		}
	}

	/** @param string $name file name @return string its extension, in lower case */
	public static function extension(string $name): string {
		return strtolower(pathinfo($name, PATHINFO_EXTENSION));
	}
}
