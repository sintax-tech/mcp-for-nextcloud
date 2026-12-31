<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Searching\ContentOnlyQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An explicit content search cannot be widened by what its own query says. */
final class ContentOnlyQueryTest extends TestCase {
	/** @return iterable<string, array{string, string}> a query, and the text sent */
	public static function queries(): iterable {
		yield 'plain words' => ['annual budget', 'annual budget'];
		yield 'a phrase, where the colon is only punctuation' => ['+"see in:filename here" -draft', '+"see :in:filename here" -draft'];
		yield 'the other words of the native syntax' => ['budget is:local', 'budget is:local'];
		yield 'only at the start of a word' => ['login:x In:filename', 'login:x In:filename'];
		yield 'a field' => ['budget in:filename', 'budget :in:filename'];
		yield 'after a stray quote' => ['"  in:filename', '"  :in:filename'];
		yield 'alone' => ['in:filename', ':in:filename'];
	}

	/** @param string $query query @param string $text text sent @return void */
	#[DataProvider('queries')]
	public function testOnlyFieldWordsBecomeText(string $query, string $text): void {
		self::assertSame($text, ContentOnlyQuery::text($query));
	}

	/** @return void No mix of quotes, escapes and spaces leaves a field word for the native parser. */
	public function testNoQueryWidensTheSearch(): void {
		$random = new \Random\Randomizer(new \Random\Engine\Mt19937(91));
		$pieces = ['in:filename', 'in:', '"', '\\', ' ', '  ', "\n", "\0", '?', 'a', '+', 'in:"b'];
		for ($i = 0; $i < 20000; $i++) {
			$query = '';
			for ($n = $random->getInt(1, 9); $n > 0; $n--) {
				$query .= $pieces[$random->getInt(0, count($pieces) - 1)];
			}
			// The native request cleans the text this way before it reads the words.
			$sent = trim(str_replace('  ', ' ', ContentOnlyQuery::text($query)));
			preg_match_all('/[^?]"(?:\\\\.|[^\\\\"])*"|\S+/', " $sent ", $words);
			self::assertSame([], array_filter($words[0], static fn (string $word): bool => str_starts_with($word, 'in:')), json_encode([$query, $sent], JSON_THROW_ON_ERROR));
		}
	}
}
