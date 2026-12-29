<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\CsvText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Tools/Tables/Stubs/tables_spreadsheet.php';

/** The text of a CSV by the line numbers the spreadsheet library gives. */
final class CsvTextTest extends TestCase {
	/** @return iterable<string, array{string, string, array<int, list<string|null>>}> content, delimiter and lines */
	public static function files(): iterable {
		yield 'numbers as written' => ["A,B\n1.50,007\n", ',', [1 => ['A', 'B'], 2 => ['1.50', '007']]];
		yield 'a quoted line break is one line' => ["A;B\n\"x\ny\";2\n", ';', [1 => ['A', 'B'], 2 => ["x\ny", '2']]];
		yield 'a blank line counts' => ["A\n\nb", ',', [1 => ['A'], 2 => [null], 3 => ['b']]];
		yield 'a mark of the encoding' => ["\xEF\xBB\xBFA\n1.0", ',', [1 => ['A'], 2 => ['1.0']]];
		yield 'a line that names the delimiter' => ["sep=;\r\nA;B\r\n1;2", ';', [1 => ['A', 'B'], 2 => ['1', '2']]];
		yield 'another encoding' => ["\xFF\xFEA\0", ',', []];
		yield 'no delimiter' => ["A\n1", '', []];
	}

	/** @param string $content bytes @param string $delimiter delimiter @param array<int, list<string|null>> $lines expected lines @return void */
	#[DataProvider('files')]
	public function testLines(string $content, string $delimiter, array $lines): void {
		$this->assertSame($lines, CsvText::lines($content, $delimiter));
	}

	/** @return void The library drops what is in quotes and joins the lines of an open quote, which it reads again with each line. */
	public function testTheEffortOfTheLibraryIsKnown(): void {
		foreach (['' => [0, 0], "ab\nabcd\nabc" => [5, 0], "a\r\nb" => [3, 0], "ab\"long text\"cd\nx" => [6, 0], "ab\"\"cd" => [6, 0], "aaa\"\n\"bbb\"\n\"ccc\nx" => [12, 14], "a\\\"b\nccccc" => [6, 0], "abc\"d\n" => [4, 6],
			"\xFF\xFEa\0\n\0b\0" => [8, 0], "\xFE\xFF\x4E\x2D" => [4, 0], "\0\0\xFE\xFF\0\0\0a" => [8, 0]] as $content => $effort) {
			self::assertSame($effort, CsvText::effort((string)$content), json_encode((string)$content, JSON_INVALID_UTF8_SUBSTITUTE));
		}
	}

	/** @return void Half a character is no text in any encoding, wherever it is; the library would drop it and see other quotes. */
	public function testOnlyWholeCharactersAreText(): void {
		foreach (['UTF-16LE' => ["\xFF\xFE", "\0\xD8"], 'UTF-16BE' => ["\xFE\xFF", "\xD8\0"], 'UTF-32LE' => ["\xFF\xFE\0\0", "\0\xD8\0\0"], 'UTF-32BE' => ["\0\0\xFE\xFF", "\0\0\xD8\0"], 'UTF-8' => ["\xEF\xBB\xBF", "\xE9"]] as $encoding => [$mark, $half]) {
			$text = static fn (string $part): string => mb_convert_encoding($part, $encoding, 'UTF-8');
			self::assertTrue(CsvText::isWellFormed($mark), $encoding);
			self::assertTrue(CsvText::isWellFormed($mark . $text("A\n\u{1F600}\u{e9}")), $encoding);
			self::assertFalse(CsvText::isWellFormed($mark . $text("A\n\"\\") . $half . $text("\"\n")), $encoding);
			self::assertFalse(CsvText::isWellFormed($mark . $text('A') . $half), $encoding);
			self::assertFalse(CsvText::isWellFormed($mark . $text('A') . "\xD8"), $encoding . ' cut short');
		}
		self::assertTrue(CsvText::isWellFormed("caf\u{e9}"));
		self::assertFalse(CsvText::isWellFormed("A\0"));
	}

	/** @return void The library reads the lines of an open quote again in every encoding it turns into UTF-8. */
	public function testAnOpenQuoteCostsTheSameInEveryEncoding(): void {
		$text = "T\n\"" . str_repeat("\u{4e2d}b\n", 50);
		[, $again] = CsvText::effort($text);
		self::assertGreaterThan(5_000, $again);
		foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF", 'UTF-32LE' => "\xFF\xFE\0\0", 'UTF-32BE' => "\0\0\xFE\xFF"] as $encoding => $mark) {
			$content = $mark . mb_convert_encoding($text, $encoding, 'UTF-8');
			self::assertSame([strlen($content), $again], CsvText::effort($content), $encoding);
		}
	}
}
