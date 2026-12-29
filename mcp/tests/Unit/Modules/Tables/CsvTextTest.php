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
}
