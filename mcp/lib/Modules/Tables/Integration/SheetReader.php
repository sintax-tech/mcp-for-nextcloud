<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Importing\SheetData;
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use OCP\ITempManager;

/**
 * Reads a CSV or XLSX file with the spreadsheet library Tables carries, the one its import uses, so the plan and the
 * import read the same sheet and the same values. The size of the file, of what an XLSX expands to and of its sheets
 * is checked before the library builds a single cell.
 */
class SheetReader {
	/** Largest file, in bytes. */
	public const MAX_BYTES = 2 * 1024 * 1024;
	/** Largest total of the expanded parts of an XLSX, in bytes. */
	public const MAX_EXPANDED = 16 * 1024 * 1024;
	/** Most cells of all sheets together, empty ones included. */
	public const MAX_CELLS = 50_000;

	private const FACTORY = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\IOFactory';
	private const DATES = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date';
	/** @var array<string, string> the reader Tables must choose for each accepted extension */
	private const READERS = ['csv' => 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv', 'xlsx' => 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx'];
	/** Marks a text file may start with, by which the library knows its encoding. */
	private const ENCODING_MARKS = ["\xEF\xBB\xBF", "\xFF\xFE", "\xFE\xFF", "\x00\x00\xFE\xFF"];

	/** @param ITempManager $temp temporary files of the server */
	public function __construct(private ITempManager $temp) {
	}

	/** @param string $name file name @return bool whether the extension is one of the two accepted */
	public static function accepts(string $name): bool {
		return isset(self::READERS[self::extension($name)]);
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
		if ($extension === 'csv') {
			self::assertText($content);
		}
		$path = $this->temp->getTemporaryFile('.' . $extension);
		if ($path === false) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		try {
			if (file_put_contents($path, $content) !== strlen($content)) {
				throw new ToolFailure(ImportRefusals::unreadable());
			}
			return $this->open($path, $extension);
		} catch (ToolFailure $refusal) {
			throw $refusal;
		} catch (\Throwable $failure) {
			throw new ToolFailure(ImportRefusals::unreadable(), 0, $failure);
		} finally {
			@unlink($path);
		}
	}

	/** @param string $path temporary copy @param string $extension its accepted extension @return SheetData the sheet */
	private function open(string $path, string $extension): SheetData {
		if ($extension === 'xlsx') {
			self::assertExpanded($path);
		}
		$reader = (self::FACTORY)::createReaderForFile($path);
		if (!is_a($reader, self::READERS[$extension])) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		$cells = 0;
		foreach ($reader->listWorksheetInfo($path) as $sheet) {
			$cells += (int)$sheet['totalRows'] * max(1, (int)$sheet['totalColumns']);
		}
		if ($cells > self::MAX_CELLS) {
			throw new ToolFailure(ImportRefusals::tooManyCells());
		}
		$book = $reader->load($path);
		try {
			$sheet = $book->getActiveSheet();
			return self::sheet($sheet, $extension === 'xlsx' ? (string)$sheet->getTitle() : '');
		} finally {
			$book->disconnectWorksheets();
		}
	}

	/** @param object $sheet native worksheet @param string $title name shown for it @return SheetData its cells */
	private static function sheet(object $sheet, string $title): SheetData {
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
				$value = $cell?->getValue();
				if ($line === 1) {
					$header[] = $value === null ? null : (string)$value;
				} elseif ($value !== null) {
					$rows[$line][$column] = self::cell($cell, $value);
				}
			}
		}
		return new SheetData($title, $header, $rows);
	}

	/** @param object $cell native cell @param mixed $value its value @return array{value:int|float|string|bool, text:string|null, formula:bool, date:bool} */
	private static function cell(object $cell, mixed $value): array {
		$formula = (bool)$cell->isFormula();
		try {
			$text = (string)$cell->getFormattedValue();
		} catch (\Throwable) {
			$text = null;
		}
		return ['value' => is_scalar($value) ? $value : (string)$value, 'text' => $text, 'formula' => $formula,
			'date' => !$formula && is_numeric($value) && (bool)(self::DATES)::isDateTime($cell)];
	}

	/** @param string $path XLSX @throws ToolFailure when it is no archive, or would expand beyond the limit */
	private static function assertExpanded(string $path): void {
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			throw new ToolFailure(ImportRefusals::unreadable());
		}
		try {
			$total = 0;
			for ($index = 0; $index < $zip->numFiles; $index++) {
				$total += (int)($zip->statIndex($index)['size'] ?? 0);
				if ($total > self::MAX_EXPANDED) {
					throw new ToolFailure(ImportRefusals::tooLarge());
				}
			}
		} finally {
			$zip->close();
		}
	}

	/** @param string $content CSV @throws ToolFailure when Tables would read its letters wrong: without a mark it takes the text as UTF-8 */
	private static function assertText(string $content): void {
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
	private static function extension(string $name): string {
		return strtolower(pathinfo($name, PATHINFO_EXTENSION));
	}
}
