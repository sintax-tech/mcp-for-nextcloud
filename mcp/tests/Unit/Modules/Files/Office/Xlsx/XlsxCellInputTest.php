<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellRef;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellValue;
use PHPUnit\Framework\TestCase;

/** The cells argument of OF-2: A1 references inside the grid, one value per cell, typed values and the per-call ceilings. */
final class XlsxCellInputTest extends TestCase {
	public function testReferencesAreParsedInsideTheGridOnly(): void {
		self::assertSame([1, 1, 'A1'], [XlsxCellRef::parse('a1')?->column, XlsxCellRef::parse('a1')?->row, XlsxCellRef::parse('a1')?->a1()]);
		self::assertSame('XFD1048576', XlsxCellRef::parse('XFD1048576')?->a1());
		self::assertSame('AA10', XlsxCellRef::parse('aa10')?->a1());
		foreach (['', 'A0', 'XFE1', 'A1048577', '$A$1', 'Plan!A1', '1A', 'A 1', 'A1:B2', 'AAAA1', 'A01'] as $bad) {
			self::assertNull(XlsxCellRef::parse($bad), $bad);
		}
		$range = XlsxCellRef::range('C3:A1');
		self::assertSame(['A1', 'C3'], [$range[0]->a1(), $range[1]->a1()]);
		self::assertNull(XlsxCellRef::range('A1:B2:C3'));
	}

	public function testValuesKeepTheirTypeAndTextIsNeutralized(): void {
		self::assertSame(['boolean', '1', 'TRUE'], self::value(true));
		self::assertSame(['number', '-7', '-7'], self::value(-7));
		self::assertSame(['number', '12.5', '12.5'], self::value(12.5));
		self::assertSame(['number', '3', '3'], self::value(3.0));
		self::assertSame(['number', '1.0e+20', '1.0e+20'], self::value(1e20));
		self::assertSame(['text', '=SUM(A1)', '=SUM(A1)'], self::value('=SUM(A1)'), 'a string stays text, never a formula');
		self::assertSame(['text', "a\tb\nc", "a\tb\nc"], self::value("a\tb\r\nc\u{200F}\u{FFFE}\x07"));
		foreach ([null, [], NAN, INF, "\xC3\x28", str_repeat('x', XlsxCellValue::MAX_TEXT_UNITS + 1), str_repeat("\u{1F600}", 16384)] as $bad) {
			self::assertNull(XlsxCellValue::from($bad));
		}
		self::assertNotNull(XlsxCellValue::from(str_repeat('é', XlsxCellValue::MAX_TEXT_UNITS)));
	}

	/** @return iterable<string,array{0:mixed,1:string}> refused maps and part of the refusal */
	public static function refused(): iterable {
		yield 'empty' => [[], 'between 1 and 200'];
		yield 'not a map' => ['A1', 'between 1 and 200'];
		yield 'too many' => [array_fill_keys(array_map(static fn (int $i): string => 'A' . $i, range(1, 201)), 1), 'between 1 and 200'];
		yield 'bad reference' => [['A1' => 1, 'Z0' => 2], 'plain A1 reference'];
		yield 'same cell twice' => [['b2' => 1, 'B2' => 2], 'Cell B2 is named more than once'];
		yield 'bad value' => [['C4' => null], 'The value of C4 must be'];
		yield 'too much text' => [['A1' => str_repeat('x', 30000), 'A2' => str_repeat('x', 30000)] + array_fill_keys(array_map(static fn (int $i): string => 'B' . $i, range(1, 40)), str_repeat('y', 30000)), 'more than 1048576 bytes'];
	}

	/** @param mixed $cells the argument @param string $message part of the refusal */
	#[\PHPUnit\Framework\Attributes\DataProvider('refused')]
	public function testRefusedMaps(mixed $cells, string $message): void {
		try {
			XlsxCellInput::parse($cells);
			self::fail('accepted');
		} catch (ToolFailure $failure) {
			self::assertStringContainsString($message, $failure->getMessage());
		}
	}

	public function testCellsKeepTheOrderGiven(): void {
		$cells = XlsxCellInput::parse(['c3' => 'x', 'A1' => 2]);
		self::assertSame(['C3', 'A1'], array_map(static fn (array $cell): string => $cell[0]->a1(), $cells));
	}

	/** @param mixed $raw argument @return array{0:string,1:string,2:string}|null kind, stored and displayed */
	private static function value(mixed $raw): ?array {
		$value = XlsxCellValue::from($raw);
		return $value === null ? null : [$value->kind, $value->stored, $value->display()];
	}
}
