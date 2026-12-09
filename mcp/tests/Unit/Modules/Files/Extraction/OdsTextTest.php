<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Michael Heuer <michael@michael-heuer.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\OdsText;
use PHPUnit\Framework\TestCase;

/** An ODS content.xml becomes one heading per sheet, one line per row and tabs between cells. */
final class OdsTextTest extends TestCase {
	private const BUDGET = 400001;

	/**
	 * @param string $sheets table:table elements
	 * @return string a content.xml with the namespaces Calc declares
	 */
	public static function document(string $sheets): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
			. ' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
			. ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
			. ' xmlns:dc="http://purl.org/dc/elements/1.1/">'
			. '<office:body><office:spreadsheet>' . $sheets . '</office:spreadsheet></office:body></office:document-content>';
	}

	/**
	 * @param string $text cell paragraph
	 * @param int $repeat table:number-columns-repeated, omitted when 1
	 */
	private static function cell(string $text, int $repeat = 1): string {
		$attribute = $repeat > 1 ? ' table:number-columns-repeated="' . $repeat . '"' : '';
		return $text === '' ? '<table:table-cell' . $attribute . '/>' : '<table:table-cell' . $attribute . '><text:p>' . $text . '</text:p></table:table-cell>';
	}

	/**
	 * @param string $cells table:table-cell elements
	 * @param int $repeat table:number-rows-repeated, omitted when 1
	 */
	private static function row(string $cells, int $repeat = 1): string {
		$attribute = $repeat > 1 ? ' table:number-rows-repeated="' . $repeat . '"' : '';
		return '<table:table-row' . $attribute . '>' . $cells . '</table:table-row>';
	}

	/**
	 * @param string $name table:name
	 * @param string $rows table:table-row elements
	 */
	private static function sheet(string $name, string $rows): string {
		return '<table:table table:name="' . $name . '"><table:table-column table:number-columns-repeated="1024"/>' . $rows . '</table:table>';
	}

	public function testEverySheetHasAHeadingAndCellsAreSeparatedByTabs(): void {
		$xml = self::document(
			self::sheet('Plan', self::row(self::cell('Event') . self::cell('Start')) . self::row(self::cell('Wacken') . self::cell('2025-07-30')))
			. self::sheet('Team &amp; Crew', self::row(self::cell('Name') . self::cell('Rolle')))
		);
		$this->assertSame("## Plan\nEvent\tStart\nWacken\t2025-07-30\n\n## Team & Crew\nName\tRolle\n", OdsText::fromXml($xml, self::BUDGET));
	}

	/** Formatting to the end of a row arrives as thousands of repeated empty cells; interior gaps keep the columns aligned. */
	public function testTrailingEmptyCellsAreDroppedAndInteriorGapsKept(): void {
		$xml = self::document(self::sheet('S', self::row(self::cell('a') . self::cell('', 2) . self::cell('b') . self::cell('', 16380))));
		$this->assertSame("## S\na\t\t\tb\n", OdsText::fromXml($xml, self::BUDGET));
	}

	/** A run of empty rows becomes one blank line; empty rows before the first row and after the last one disappear. */
	public function testEmptyRowsCollapseAndTrailingRowsVanish(): void {
		$empty = self::row(self::cell('', 1024));
		$xml = self::document(self::sheet('S', $empty . self::row(self::cell('one')) . self::row(self::cell('', 1024), 5) . self::row(self::cell('two')) . self::row(self::cell('', 1024), 1048570)));
		$this->assertSame("## S\none\n\ntwo\n", OdsText::fromXml($xml, self::BUDGET));
	}

	public function testARepeatedRowWithContentIsWrittenEachTime(): void {
		$xml = self::document(self::sheet('S', self::row(self::cell('x') . self::cell('y'), 3)));
		$this->assertSame("## S\nx\ty\nx\ty\nx\ty\n", OdsText::fromXml($xml, self::BUDGET));
	}

	/** A row with content repeated a million times stops at the row cap, and the budget stops the output earlier. */
	public function testRepeatedContentIsBounded(): void {
		$xml = self::document(self::sheet('S', self::row(self::cell('x'), 1048576)));
		$this->assertSame(1000, substr_count(OdsText::fromXml($xml, self::BUDGET), "x\n"));
		$this->assertLessThanOrEqual(110, strlen(OdsText::fromXml($xml, 100)));
	}

	/** A wide row with content cannot grow one line past the budget. */
	public function testAWideRowIsBounded(): void {
		$xml = self::document(self::sheet('S', self::row(self::cell(str_repeat('w', 100), 16384) . self::cell('end'))));
		$this->assertLessThanOrEqual(1300, strlen(OdsText::fromXml($xml, 1000)));
	}

	public function testParagraphsSpacesTabsAndLineBreaksStayOnTheCellLine(): void {
		$cell = '<table:table-cell><text:p>first<text:s text:c="2"/>part<text:tab/>tab</text:p><text:p>second<text:line-break/>line</text:p></table:table-cell>';
		$xml = self::document(self::sheet('S', self::row($cell . self::cell('next'))));
		$this->assertSame("## S\nfirst  part tab second line\tnext\n", OdsText::fromXml($xml, self::BUDGET));
	}

	public function testCommentsAreNotCellContent(): void {
		$cell = '<table:table-cell><office:annotation><dc:creator>AJ</dc:creator><text:p>internal note</text:p></office:annotation><text:p>value</text:p></table:table-cell>';
		$xml = self::document(self::sheet('S', self::row($cell)));
		$this->assertSame("## S\nvalue\n", OdsText::fromXml($xml, self::BUDGET));
	}

	public function testMergedCellsKeepTheirColumn(): void {
		$row = '<table:table-cell table:number-columns-spanned="2"><text:p>wide</text:p></table:table-cell><table:covered-table-cell/>' . self::cell('next');
		$xml = self::document(self::sheet('S', self::row($row)));
		$this->assertSame("## S\nwide\t\tnext\n", OdsText::fromXml($xml, self::BUDGET));
	}

	public function testMalformedXmlIsAnError(): void {
		$this->expectException(\RuntimeException::class);
		OdsText::fromXml(self::document(self::sheet('S', '<table:table-row><table:table-cell>')), self::BUDGET);
	}

	/** An external entity is neither loaded nor substituted. */
	public function testExternalEntitiesAreNotResolved(): void {
		$secret = tempnam(sys_get_temp_dir(), 'mcpods');
		file_put_contents($secret, 'SECRET_CONTENT');
		try {
			$xml = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file://' . $secret . '">]>'
				. substr(self::document(self::sheet('S', self::row(self::cell('&x;')))), strlen('<?xml version="1.0" encoding="UTF-8"?>'));
			try {
				$text = OdsText::fromXml($xml, self::BUDGET);
			} catch (\RuntimeException) {
				$text = '';
			}
			$this->assertStringNotContainsString('SECRET_CONTENT', $text);
		} finally {
			unlink($secret);
		}
	}
}
