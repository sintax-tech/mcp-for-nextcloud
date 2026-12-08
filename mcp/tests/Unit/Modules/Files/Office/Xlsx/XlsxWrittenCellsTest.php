<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellValue;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxRefusal;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWrittenCells;
use PHPUnit\Framework\TestCase;

/** The last guard of an edit: the new worksheet, parsed again, must hold every value asked for, or nothing is written. */
final class XlsxWrittenCellsTest extends TestCase {
	/** @return iterable<string,array{0:string,1:bool}> sheetData of the new worksheet and whether it holds A1="a b", B1=2, C1=TRUE */
	public static function sheets(): iterable {
		$a = '<c r="A1" t="inlineStr"><is><t xml:space="preserve">a b</t></is></c>';
		$b = '<c r="B1"><v>2</v></c>';
		$c = '<c r="C1" t="b"><v>1</v></c>';
		yield 'faithful' => ['<row r="1">' . $a . $b . $c . '</row>', true];
		yield 'text dropped by the serializer' => ['<row r="1"><c r="A1" t="inlineStr"><is><t/></is></c>' . $b . $c . '</row>', false];
		yield 'a cell missing' => ['<row r="1">' . $a . $c . '</row>', false];
		yield 'wrong type' => ['<row r="1">' . $a . '<c r="B1" t="inlineStr"><is><t>2</t></is></c>' . $c . '</row>', false];
		yield 'wrong boolean' => ['<row r="1">' . $a . $b . '<c r="C1" t="b"><v>0</v></c></row>', false];
		yield 'unreadable' => ['<row r="1">' . $a . $b . $c, false];
	}

	/** @param string $data sheetData children @param bool $faithful whether the guard lets it through */
	#[\PHPUnit\Framework\Attributes\DataProvider('sheets')]
	public function testEveryEditedCellMustReadBackAsAsked(string $data, bool $faithful): void {
		$xml = '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData>' . $data . '</sheetData></worksheet>';
		try {
			XlsxWrittenCells::assertMatches($xml, XlsxCellInput::parse(['A1' => 'a b', 'B1' => 2, 'C1' => true]));
			self::assertTrue($faithful, 'a sheet that lost a value was let through');
		} catch (XlsxRefusal $refusal) {
			self::assertFalse($faithful, 'a faithful sheet was refused');
			self::assertSame(XlsxRefusal::NOT_FAITHFUL, $refusal->reason);
		}
	}

	public function testTextOutsideTheXmlCharactersNeverReachesTheSheet(): void {
		// Controls are removed or turned into line breaks, the two noncharacters are removed; what is left is XML text.
		foreach (["a\x01b", "a\x0Bb", "a\x0Cb", "a\x1Fb", "a\u{FFFE}b", "a\u{FFFF}b", "a\x7Fb", "a\u{85}b"] as $raw) {
			$value = XlsxCellValue::from($raw);
			self::assertNotNull($value);
			self::assertSame(0, preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value->stored), bin2hex($raw));
		}
		self::assertNull(XlsxCellValue::from("a\xED\xA0\x80b"), 'an encoded surrogate is not UTF-8');
	}
}
