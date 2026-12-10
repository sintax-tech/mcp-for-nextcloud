<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Office\XlsxEscapes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `_xHHHH_` escapes of XLSX strings: a second escape is consumed only when it closes a valid surrogate pair, so an
 * escape right before a pair, or a pair split by other text, never loses a character.
 */
final class XlsxEscapesTest extends TestCase {
	/** @return iterable<string,array{string,string}> stored string and what Excel shows */
	public static function strings(): iterable {
		yield 'plain' => ['sem escape', 'sem escape'];
		yield 'one character' => ['A_x0042_C', 'ABC'];
		yield 'a pair' => ['_xD83D__xDE00_', "\u{1F600}"];
		yield 'an escape before a pair' => ['_x0041__xD83D__xDE00_', "A\u{1F600}"];
		yield 'two pairs in a row' => ['_xD83D__xDE00__xD83D__xDE01_', "\u{1F600}\u{1F601}"];
		yield 'two plain escapes in a row' => ['_x0041__x0042_', 'AB'];
		yield 'a lone high surrogate' => ['_xD83D_x', "\u{FFFD}x"];
		yield 'a high surrogate before a plain escape' => ['_xD83D__x0041_', "\u{FFFD}A"];
		yield 'a lone low surrogate' => ['_xDE00_', "\u{FFFD}"];
		yield 'an escaped underscore keeps a literal escape' => ['_x005F_x0041_', '_x0041_'];
		yield 'not an escape' => ['_x12_ _xZZZZ_', '_x12_ _xZZZZ_'];
	}

	/** @param string $stored the stored string @param string $shown what Excel shows */
	#[DataProvider('strings')]
	public function testDecode(string $stored, string $shown): void {
		self::assertSame($shown, XlsxEscapes::decode($stored));
	}
}
