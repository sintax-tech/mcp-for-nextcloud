<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{SheetArchive, SheetMemory};
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What an XLSX makes the spreadsheet library build is counted before the library sees it. */
final class SheetArchiveTest extends TestCase {
	private const SHEET = 'xl/worksheets/sheet1.xml';

	/** @return iterable<string, array{array<string, string>, string}> parts and the refusal */
	public static function refused(): iterable {
		$cells = ImportRefusals::tooManyCells();
		$over = SheetArchive::MAX_CELLS + 1;
		yield 'cells' => [[self::SHEET => '<sheetData>' . str_repeat('<c/>', $over) . '</sheetData>'], $cells];
		yield 'cells of two sheets' => [[self::SHEET => '<d>' . str_repeat('<c/>', 25_001) . '</d>', 'xl/worksheets/sheet2.xml' => '<d>' . str_repeat('<c/>', 25_000) . '</d>'], $cells];
		yield 'columns formatted as a range' => [[self::SHEET => '<cols>' . str_repeat('<col min="1" max="16384"/>', 4) . '</cols>'], $cells];
		yield 'a link over a range' => [[self::SHEET => '<w><hyperlink ref="A1:A' . $over . '"/></w>'], $cells];
		yield 'a link over whole columns' => [[self::SHEET => '<w><hyperlink ref="A:B"/></w>'], $cells];
		yield 'a warning ignored over ranges' => [[self::SHEET => '<w><ignoredError sqref="A1 $B$2:XFD5"/></w>'], $cells];
		yield 'merged cells' => [[self::SHEET => '<w><mergeCell ref="A1:C10000"/><mergeCell ref="E1:F' . 10_001 . '"/></w>'], $cells];
		yield 'a reversed range' => [[self::SHEET => '<w><hyperlink ref="A' . $over . ':A1"/></w>'], $cells];
		yield 'formats' => [['xl/styles.xml' => '<s>' . str_repeat('<xf/>', 12_501) . '</s>'], $cells];
		yield 'formatted text' => [['xl/sharedStrings.xml' => '<s>' . str_repeat('<r><t>a</t></r>', 12_501) . '</s>'], $cells];
		yield 'sheets' => [['xl/workbook.xml' => '<s>' . str_repeat('<sheet/>', 501) . '</s>'], $cells];
		yield 'elements the library keeps' => [['xl/any.xml' => '<s>' . str_repeat('<n a="1" b="2" c="3"/>', 100_000) . '</s>'], $cells];
		yield 'a prefix for the names' => [[self::SHEET => '<x:d xmlns:x="u">' . str_repeat('<x:c/>', $over) . '</x:d>'], $cells];
		yield 'a document type' => [[self::SHEET => '<!DOCTYPE d [<!ENTITY a "b">]><d>&a;</d>'], ImportRefusals::unreadable()];
		yield 'an external entity' => [['xl/sharedStrings.xml' => '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY a SYSTEM "file:///etc/passwd">]><d>&a;</d>'], ImportRefusals::unreadable()];
		yield 'broken XML' => [[self::SHEET => '<d><c></d>'], ImportRefusals::unreadable()];
		yield 'many bytes in a few' => [['xl/media/image.bin' => str_repeat('0', SheetArchive::MAX_EXPANDED + 1)], ImportRefusals::tooLarge()];
		yield 'many bytes in two parts' => [['a.bin' => str_repeat('0', SheetArchive::MAX_EXPANDED), 'b.bin' => '0'], ImportRefusals::tooLarge()];
	}

	/** @param array<string, string> $parts parts @param string $refusal expected answer @return void */
	#[DataProvider('refused')]
	public function testAnArchiveOverALimitIsRefused(array $parts, string $refusal): void {
		$this->expectExceptionObject(new ToolFailure($refusal));
		self::check($parts);
	}

	/** @return void the limits themselves, a drawing browsers wrote and parts that are no XML pass */
	public function testAnArchiveWithinTheLimitsPasses(): void {
		$this->expectNotToPerformAssertions();
		self::check([self::SHEET => '<w><cols><col min="1" max="16384"/><col min="3"/></cols><hyperlink ref="A1:B2"/><hyperlink ref="A1"/></w>',
			'xl/drawings/vmlDrawing1.vml' => '<xml><br></xml>', 'xl/media/image1.png' => "\x89PNG", 'docProps/empty.xml' => '']);
		self::check([self::SHEET => '<d>' . str_repeat('<c/>', SheetArchive::MAX_CELLS) . '</d>']);
	}

	/** @return void a formula is found in any sheet by the namespace of sheets; charts, rules and names of other elements are none */
	public function testAFormulaIsFoundInAnySheet(): void {
		$sheet = static fn (string $cell, string $space = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'): string => '<worksheet xmlns="' . $space . '"><c>' . $cell . '</c></worksheet>';
		$second = 'xl/worksheets/sheet2.xml';
		$this->assertTrue(self::check([self::SHEET => $sheet('<v>1</v>'), $second => $sheet('<f>1+1</f>')])->formula);
		$this->assertTrue(self::check([$second => $sheet('<f/>', 'http://purl.oclc.org/ooxml/spreadsheetml/main')])->formula);
		$this->assertTrue(self::check([$second => '<x:worksheet xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><x:f>1</x:f></x:worksheet>'])->formula);
		$this->assertFalse(self::check([self::SHEET => $sheet('<v>1</v><formula>A1</formula>'), 'xl/charts/chart1.xml' => '<c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:f>Plan!A1</c:f></c:chart>'])->formula);
	}

	/** @return void what the process has no memory for is refused while it is counted, whatever size a part declares */
	public function testAnArchiveTheMemoryIsTooSmallForIsRefused(): void {
		$free = static fn (int $bytes): SheetMemory => new SheetMemory(2 * $bytes, static fn (): int => 0);
		$this->assertSame(1_000, self::check([self::SHEET => '<d>' . str_repeat('<c/>', 1_000) . '</d>'], $free(2_000_000))->cells);
		foreach (['cells' => [self::SHEET => '<d>' . str_repeat('<c/>', 2_000) . '</d>'], 'elements' => ['xl/any.xml' => '<d>' . str_repeat('<n a="1"/>', 8_000) . '</d>'],
			'bytes' => ['xl/media/a.bin' => str_repeat('0', 1_000_001)], 'bytes of two parts' => ['a.bin' => str_repeat('0', 600_000), 'b.bin' => str_repeat('0', 600_000)]] as $case => $parts) {
			try {
				self::check($parts, $free(2_000_000));
				$this->fail($case);
			} catch (ToolFailure $refusal) {
				$this->assertSame(ImportRefusals::memory(), $refusal->getMessage(), $case);
			}
		}
	}

	/** @return void a file that is no archive cannot be read */
	public function testAnotherFileIsRefused(): void {
		$this->expectExceptionObject(new ToolFailure(ImportRefusals::unreadable()));
		SheetArchive::check(__FILE__, new SheetMemory(0));
	}

	/** @return void the parser errors of the process are left as they were */
	public function testTheParserIsLeftAsItWas(): void {
		$before = libxml_use_internal_errors(false);
		try {
			self::check([self::SHEET => '<d/>']);
			$this->assertFalse(libxml_use_internal_errors(false));
			$this->assertSame([], libxml_get_errors());
		} finally {
			libxml_use_internal_errors($before);
		}
	}

	/** @param array<string, string> $parts parts by name @param SheetMemory|null $memory memory of the process, without end when left out @return SheetArchive what an archive of them holds */
	private static function check(array $parts, ?SheetMemory $memory = null): SheetArchive {
		$path = (string)tempnam(sys_get_temp_dir(), 'mcp-archive');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		try {
			return SheetArchive::check($path, $memory ?? new SheetMemory(0));
		} finally {
			unlink($path);
		}
	}
}
