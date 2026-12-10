<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every list read from a part (relationships, sheets, shared strings, slide ids, the cells of a row) and every start
 * tag (its attributes) has a ceiling checked before the item is kept, within the bytes a part may have. Each case
 * is a real package whose part (about 8 MiB) is far within the part ceiling yet holds hundreds of thousands of items; it is read in a
 * PHP of its own with memory_limit=64M, refused whole, and the resident memory of that process barely grows.
 */
final class OfficeListBudgetTest extends TestCase {
	/** @return iterable<string,array{string}> the flooded list */
	public static function floods(): iterable {
		foreach (['relationships', 'sheets', 'shared strings', 'slide ids', 'cells of one row', 'attributes of one tag'] as $case) {
			yield $case => [$case];
		}
	}

	/** @param string $case the flooded list */
	#[DataProvider('floods')]
	public function testAListPastItsCeilingIsRefusedBeforeItIsKept(string $case): void {
		[$bytes, $kind] = self::package($case);
		[$status, $output] = OoxmlFixture::readInLowMemory($bytes, $kind, true);
		self::assertSame(0, $status, $output);
		self::assertMatchesRegularExpression('/^refused rss\+\d+$/', $output);
		self::assertLessThan(24, (int)substr($output, strlen('refused rss+')), 'RSS growth in MiB');
	}

	/** Below the ceilings a workbook with many sheets and strings and a deck with many slides read as before. */
	public function testRealisticListsStillRead(): void {
		$sheets = [];
		for ($i = 1; $i <= 200; $i++) {
			$sheets['S' . $i] = '<row r="1"><c r="A1" t="s"><v>' . ($i - 1) . '</v></c></row>';
		}
		$text = $this->text(OoxmlFixture::xlsx($sheets, array_map(static fn (int $i): string => '<t>v' . $i . '</t>', range(1, 200))), 'xlsx');
		self::assertStringContainsString("## S200\nv200", $text);
		$slides = array_fill(0, 300, [OoxmlFixture::shape('', 'slide'), null]);
		self::assertStringContainsString('## Slide 300', $this->text(OoxmlFixture::pptx($slides), 'pptx'));
	}

	/** @param string $bytes the package @param string $kind xlsx or pptx @return string its text */
	private function text(string $bytes, string $kind): string {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'off'));
		return (new OfficeDocumentText(new OfficePackages($temp)))->read($bytes, $kind)['text'];
	}

	/**
	 * @param string $case the flooded list
	 * @return array{0:string,1:string} the package and its kind
	 */
	private static function package(string $case): array {
		$ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . OoxmlFixture::REL . '"';
		$p = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="' . OoxmlFixture::REL . '"';
		$items = '';
		switch ($case) {
			case 'relationships':
				for ($i = 0; $i < 180000; $i++) {
					$items .= '<Relationship Id="r' . bin2hex(random_bytes(3)) . '" Type="t" Target="x"/>';
				}
				$rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $items . '</Relationships>';
				return [OoxmlFixture::replace(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'a'), null]]), ['ppt/_rels/presentation.xml.rels' => $rels]), 'pptx'];
			case 'sheets':
				for ($i = 0; $i < 230000; $i++) {
					$items .= '<sheet name="' . bin2hex(random_bytes(3)) . '" r:id="r' . bin2hex(random_bytes(3)) . '"/>';
				}
				return [OoxmlFixture::replace(OoxmlFixture::xlsx(['S' => '']), ['xl/workbook.xml' => '<?xml version="1.0"?><workbook ' . $ns . '><sheets>' . $items . '</sheets></workbook>']), 'xlsx'];
			case 'shared strings':
				for ($i = 0; $i < 400000; $i++) {
					$items .= '<si><t>' . bin2hex(random_bytes(2)) . '</t></si>';
				}
				return [OoxmlFixture::replace(OoxmlFixture::xlsx(['S' => '']), ['xl/sharedStrings.xml' => '<?xml version="1.0"?><sst ' . $ns . '>' . $items . '</sst>']), 'xlsx'];
			case 'slide ids':
				for ($i = 0; $i < 250000; $i++) {
					$items .= '<p:sldId id="1" r:id="r' . bin2hex(random_bytes(3)) . '"/>';
				}
				return [OoxmlFixture::replace(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'a'), null]]), ['ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation ' . $p . '><p:sldIdLst>' . $items . '</p:sldIdLst></p:presentation>']), 'pptx'];
			case 'cells of one row':
				for ($i = 0; $i < 500000; $i++) {
					$items .= '<c><v>' . dechex(random_int(1, 15)) . '</v></c>';
				}
				return [OoxmlFixture::xlsx(['S' => '<row r="1">' . $items . '</row>']), 'xlsx'];
			default:
				for ($i = 0; $i < 800000; $i++) {
					$items .= ' a' . base_convert((string)$i, 10, 36) . '=""';
				}
				return [OoxmlFixture::replace(OoxmlFixture::xlsx(['S' => '']), ['xl/workbook.xml' => '<?xml version="1.0"?><workbook ' . $ns . '><sheets><sheet name="S" r:id="rId1"' . $items . '/></sheets></workbook>']), 'xlsx'];
		}
	}
}
