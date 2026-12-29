<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{SheetArchive, SheetMemory, SheetReader};
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TemporaryFiles;
use OCA\Tables\Vendor\PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Tools/Tables/Stubs/tables_spreadsheet.php';

/** Limits of the file, checked before the library builds a cell, and the copy that never stays on the server. */
final class SheetReaderTest extends TestCase {
	private TemporaryFiles $temporary;

	/** @return void */
	protected function setUp(): void {
		$this->temporary = new TemporaryFiles();
		Spreadsheet::$open = 0;
	}

	/** @return void Each file handed out is gone and each workbook is closed, whatever the reading gave. */
	protected function tearDown(): void {
		foreach ($this->temporary->given as $path) self::assertFileDoesNotExist($path);
		self::assertSame(0, Spreadsheet::$open);
	}

	/** @return void Cells keep their type, their text and their place; a line that has none is still a line. */
	public function testACsvIsReadAsItsCells(): void {
		$sheet = $this->read('Prices.CSV', "Name,Price,,Active\nTea,1.5,note,TRUE\n,,,\n\"One, two\",007,,false\n");
		self::assertSame('', $sheet->title);
		self::assertSame(['Name', 'Price', null, 'Active'], $sheet->header);
		self::assertSame([2, 3, 4], array_keys($sheet->rows));
		self::assertSame(['Tea', 1.5, 'note', true], array_column($sheet->rows[2], 'value'));
		self::assertSame([], $sheet->rows[3]);
		self::assertSame([0 => 'One, two', 1 => '007', 3 => false], array_map(static fn (array $cell): mixed => $cell['value'], $sheet->rows[4]));
		self::assertCount(1, $this->temporary->given);
		self::assertStringEndsWith('.csv', $this->temporary->given[0]);
	}

	/** @return void Dates of an XLSX are marked, and the sheet that was open gives its name. */
	public function testAnXlsxTellsItsDates(): void {
		$sheet = $this->read('book.xlsx', self::xlsx(['title' => 'Stock', 'rows' => [['When', 'Total'],
			[['v' => 45000, 'date' => true, 'text' => '2023-03-15'], ['v' => 2.5, 'text' => '2,50']]]]));
		self::assertSame('Stock', $sheet->title);
		self::assertSame(['value' => 45000, 'text' => '2023-03-15', 'date' => true], $sheet->rows[2][0]);
		self::assertSame(['value' => 2.5, 'text' => '2,50', 'date' => false], $sheet->rows[2][1]);
	}

	/**
	 * @param string $name file name
	 * @param string $content bytes
	 * @param string $refusal expected answer
	 * @param int $copies temporary files it may have needed
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testAFileOverALimitOrOfAnotherKindIsRefused(string $name, string $content, string $refusal, int $copies): void {
		try {
			$this->read($name, $content);
			self::fail('The file was read.');
		} catch (ToolFailure $failure) {
			self::assertSame($refusal, $failure->getMessage());
		}
		self::assertCount($copies, $this->temporary->given);
	}

	/** @return array<string, array{string, string, string, int}> */
	public static function refused(): array {
		$ok = ['title' => 'S', 'rows' => [['A'], ['b']]];
		return [
			'another extension' => ['book.ods', 'x', ImportRefusals::type(), 0],
			'no extension' => ['book', 'x', ImportRefusals::type(), 0],
			'one byte too many' => ['a.csv', str_repeat('a', SheetReader::MAX_BYTES + 1), ImportRefusals::tooLarge(), 0],
			'letters that are not UTF-8' => ['a.csv', "Nome\nJo\xE3o\n", ImportRefusals::encoding(), 0],
			'an XLSX named CSV' => ['a.csv', self::xlsx($ok), ImportRefusals::encoding(), 0],
			'a quote open over many lines' => ['a.csv', "A\n\"" . str_repeat("b\n", 100_000) . '"', ImportRefusals::unreadable(), 0],
			'the same in UTF-16LE' => ['a.csv', "\xFF\xFE" . mb_convert_encoding("A\n\"" . str_repeat("b\n", 340_000), 'UTF-16LE', 'UTF-8'), ImportRefusals::unreadable(), 0],
			'the same in UTF-16BE' => ['a.csv', "\xFE\xFF" . mb_convert_encoding("A\n\"" . str_repeat("b\n", 340_000), 'UTF-16BE', 'UTF-8'), ImportRefusals::unreadable(), 0],
			'a quote the library sees open behind half a character, UTF-16LE' => ['a.csv', "\xFF\xFE" . mb_convert_encoding("A\n\"\\", 'UTF-16LE', 'UTF-8') . "\0\xD8" . mb_convert_encoding("\"\n" . str_repeat("b\n", 297_500), 'UTF-16LE', 'UTF-8'), ImportRefusals::encoding(), 0],
			'a quote the library sees open behind half a character, UTF-16BE' => ['a.csv', "\xFE\xFF" . mb_convert_encoding("A\n\"\\", 'UTF-16BE', 'UTF-8') . "\xD8\0" . mb_convert_encoding("\"\n" . str_repeat("b\n", 297_500), 'UTF-16BE', 'UTF-8'), ImportRefusals::encoding(), 0],
			'text named XLSX' => ['a.xlsx', "A\nb\n", ImportRefusals::unreadable(), 1],
			'a broken sheet' => ['a.xlsx', self::xlsx([], 'nothing'), ImportRefusals::unreadable(), 1],
			'an archive that expands too much' => ['a.xlsx', self::xlsx($ok, null, SheetArchive::MAX_EXPANDED), ImportRefusals::tooLarge(), 1],
			'one cell too many' => ['a.xlsx', self::xlsx($ok + ['size' => [SheetArchive::MAX_CELLS + 1, 1]]), ImportRefusals::tooManyCells(), 1],
			'rows with no column at all' => ['a.xlsx', self::xlsx($ok + ['size' => [SheetArchive::MAX_CELLS + 1, 0]]), ImportRefusals::tooManyCells(), 1],
			'a grid of formatted cells without data' => ['a.xlsx', self::xlsx($ok + ['grid' => [4, 'XFD']]), ImportRefusals::tooManyCells(), 1],
			'a formula without a result' => ['a.xlsx', self::xlsx(['title' => 'S', 'rows' => [['A', 'B'], ['b', ['v' => '=1+2', 'formula' => true]]]]), ImportRefusals::formula('B2'), 1],
			'a line with more columns than a sheet' => ['a.csv', "A\nb\n" . str_repeat(';', 16_384), ImportRefusals::tooManyCells(), 0],
		];
	}

	/** @return void A formula of a sheet that is not imported is refused too: the library would read it. */
	public function testAFormulaInAnotherSheetIsRefused(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'mcp-test');
		file_put_contents($path, self::xlsx(['title' => 'S', 'rows' => [['A'], ['b']]]));
		$zip = new \ZipArchive();
		$zip->open($path);
		$zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><f>1+1</f></worksheet>');
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);
		$this->expectExceptionObject(new ToolFailure(ImportRefusals::formulaElsewhere()));
		$this->read('a.xlsx', $content);
	}

	/** @return void A sheet the process has no memory for is refused before the library builds it, or before its grid is read. */
	public function testASheetTheMemoryIsTooSmallForIsRefused(): void {
		$free = static fn (int $bytes): SheetMemory => new SheetMemory(2 * $bytes, static fn (): int => 0);
		$row = str_repeat('a,', 19) . "a\n";
		self::assertCount(200, $this->read('a.csv', str_repeat($row, 201), $free(23_000_000))->rows);
		foreach (['a.csv' => str_repeat($row, 201), 'a.xlsx' => self::xlsx(['title' => 'S', 'rows' => [['A'], ['b']], 'size' => [4_000, 2]])] as $name => $content) {
			try {
				$this->read($name, $content, $free(21_000_000));
				self::fail($name);
			} catch (ToolFailure $refusal) {
				self::assertSame(ImportRefusals::memory(), $refusal->getMessage(), $name);
			}
		}
	}

	/** @return void Without the memory to find out what a file is, neither a copy is made nor the library asked; text in UTF-16 grows while it is read. */
	public function testAFileIsWeighedBeforeTheLibrarySeesIt(): void {
		$utf16 = "\xFF\xFE" . str_repeat("a\0,\0b\0\n\0", 240_000);
		$xlsx = self::xlsx(['title' => 'S', 'rows' => [['A'], ['b']]]);
		$line = "A\n" . str_repeat('b', 1_000_000);
		self::assertCount(1, $this->read('a.csv', $line, new SheetMemory(160 * 1024 * 1024, static fn (): int => 0))->rows);
		$this->temporary->given = [];
		foreach ([['a.csv', $line, 100], ['a.csv', $utf16, 100], ['a.csv', $utf16, 3], ['a.csv', $utf16, 60], ['a.csv', "A\nb\n", 30], ['a.xlsx', $xlsx, 3], ['a.xlsx', $xlsx, 30]] as [$name, $content, $megabytes]) {
			try {
				$this->read($name, $content, new SheetMemory($megabytes * 1024 * 1024, static fn (): int => 0));
				self::fail($name . ' with ' . $megabytes);
			} catch (ToolFailure $refusal) {
				self::assertSame(ImportRefusals::memory(), $refusal->getMessage());
			}
		}
		self::assertSame([], $this->temporary->given);
	}

	/** @return void The limits themselves are accepted. */
	public function testAFileAtTheLimitsIsRead(): void {
		self::assertSame(['A'], $this->read('a.xlsx', self::xlsx(['title' => 'S', 'rows' => [['A'], ['b']], 'grid' => [3, 'XFD'], 'size' => [SheetArchive::MAX_CELLS, 1]]))->header);
		$text = "A\n" . str_repeat('b', SheetReader::MAX_BYTES - 2);
		self::assertSame(SheetReader::MAX_BYTES - 2, strlen($this->read('a.csv', $text)->rows[2][0]['value']));
	}

	/** @return void A number of a CSV keeps the text it is written with, also after a line that names the delimiter. */
	public function testANumberOfACsvKeepsItsText(): void {
		self::assertSame([['value' => 1.5, 'text' => '1.50', 'date' => false], ['value' => '007', 'text' => '007', 'date' => false]],
			array_values($this->read('a.csv', "A,B\n1.50,007\n")->rows[2]));
	}

	/** @return void Text that starts with its encoding mark is left to the library. */
	public function testAMarkedTextIsLeftToTheLibrary(): void {
		self::assertSame([2], array_keys($this->read('a.csv', "\xFF\xFEN\0\n\0x\0")->rows));
	}

	/** @return void A server with no room for the copy says the file could not be read. */
	public function testNoRoomForTheCopy(): void {
		$this->temporary->full = true;
		$this->expectExceptionObject(new ToolFailure(ImportRefusals::unreadable()));
		$this->read('a.csv', "A\nb\n");
	}

	/** @param string $name file name @param string $content bytes @param SheetMemory|null $memory memory of the process, without end when left out @return \OCA\Mcp\Modules\Tables\Importing\SheetData */
	private function read(string $name, string $content, ?SheetMemory $memory = null): \OCA\Mcp\Modules\Tables\Importing\SheetData {
		return (new SheetReader($this->temporary, $memory ?? new SheetMemory(0)))->read($name, $content);
	}

	/**
	 * @param array<string, mixed> $sheet sheet of the stub library
	 * @param string|null $raw content instead of the sheet
	 * @param int $padding size of another part, which compresses to almost nothing
	 * @return string archive
	 */
	private static function xlsx(array $sheet, ?string $raw = null, int $padding = 0): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'mcp-xlsx');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('sheet.json', $raw ?? json_encode($sheet, JSON_THROW_ON_ERROR));
		if ($padding > 0) $zip->addFromString('padding', str_repeat('0', $padding));
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);
		return $content;
	}
}
