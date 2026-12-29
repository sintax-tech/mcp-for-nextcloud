<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\SheetArchive;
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

	/** @return void a file that is no archive cannot be read */
	public function testAnotherFileIsRefused(): void {
		$this->expectExceptionObject(new ToolFailure(ImportRefusals::unreadable()));
		SheetArchive::check(__FILE__);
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

	/** @param array<string, string> $parts parts by name @return void checks an archive of them */
	private static function check(array $parts): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'mcp-archive');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($parts as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		try {
			SheetArchive::check($path);
		} finally {
			unlink($path);
		}
	}
}
