<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UI-SC, N5: the owner's card picker asks Deck for one board at a time, at most 50 cards per page, with a search text
 * of at most 100 characters kept exactly as typed and an opaque cursor from the previous page. Anything outside these
 * bounds is refused before Deck is asked.
 */
final class PersonalCardQueryTest extends TestCase {
	/**
	 * Exercise test the defaults ask for the first fifty cards without search.
	 * @return void No value is returned.
	 */
	public function testTheDefaultsAskForTheFirstFiftyCardsWithoutSearch(): void {
		$query = new PersonalCardQuery('7');
		$this->assertSame(['7', '', null, 50], [$query->boardId, $query->search, $query->cursor, $query->pageSize]);
	}

	/**
	 * Exercise test the limits themselves are accepted.
	 * @return void No value is returned.
	 */
	public function testTheLimitsThemselvesAreAccepted(): void {
		$query = new PersonalCardQuery('9223372036854775807', str_repeat('é', 100), str_repeat('c', 256), 1);
		$this->assertSame(100, mb_strlen($query->search));
		$this->assertSame(1, $query->pageSize);
		$this->assertSame(50, (new PersonalCardQuery('7', '', null, 50))->pageSize);
	}

	/**
	 * Exercise test the search is kept exactly as typed.
	 * @return void No value is returned.
	 */
	public function testTheSearchIsKeptExactlyAsTyped(): void {
		$this->assertSame('  Q3 Budget  ', (new PersonalCardQuery('7', '  Q3 Budget  '))->search);
	}

	/** @return array<string, array{string, string, ?string, int}> */
	public static function outOfBounds(): array {
		return [
			'board zero' => ['0', '', null, 50],
			'board leading zero' => ['07', '', null, 50],
			'board above bigint' => ['9223372036854775808', '', null, 50],
			'board not a number' => ['finance', '', null, 50],
			'board negative' => ['-7', '', null, 50],
			'search of 101 characters' => ['7', str_repeat('a', 101), null, 50],
			'search with a NUL byte' => ['7', "a\0b", null, 50],
			'search not UTF-8' => ['7', "\xC3\x28", null, 50],
			'empty cursor' => ['7', '', '', 50],
			'cursor above 256 bytes' => ['7', '', str_repeat('c', 257), 50],
			'page size zero' => ['7', '', null, 0],
			'page size above 50' => ['7', '', null, 51],
		];
	}

	/**
	 * Exercise test anything outside the bounds is refused before deck.
	 * @param string $board Argument for this focused test anything outside the bounds is refused before deck operation.
	 * @param string $search Bounded native search input.
	 * @param ?string $cursor Argument for this focused test anything outside the bounds is refused before deck operation.
	 * @param int $size Argument for this focused test anything outside the bounds is refused before deck operation.
	 * @return void No value is returned.
	 */
	#[DataProvider('outOfBounds')]
	public function testAnythingOutsideTheBoundsIsRefusedBeforeDeck(string $board, string $search, ?string $cursor, int $size): void {
		$this->expectException(InvalidArgumentException::class);
		new PersonalCardQuery($board, $search, $cursor, $size);
	}
}
