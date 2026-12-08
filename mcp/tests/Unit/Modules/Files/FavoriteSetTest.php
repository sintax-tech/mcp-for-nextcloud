<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Tests\Unit\Tools\Files\FakeFavorites;
use OCP\ITagManager;
use PHPUnit\Framework\TestCase;

/**
 * The actor's own favorites, read natively once per request: true and false are what Nextcloud says, and a state
 * Nextcloud cannot tell is null, never false.
 */
final class FavoriteSetTest extends TestCase {
	/**
	 * A favorite is true and any other file false, for the actor's own favorites only, read once per actor.
	 *
	 * @return void
	 */
	public function testTheActorsOwnFavoritesAreReadOnce(): void {
		$native = new FakeFavorites();
		$native->favorites = ['alice' => [42, 7, 42], 'bob' => [99]];
		$set = new FavoriteSet($native);
		self::assertSame([true, true, false, false], [$set->isFavorite('alice', 42), $set->isFavorite('alice', 7),
			$set->isFavorite('alice', 99), $set->isFavorite('alice', 1)]);
		self::assertSame([42, 7], $set->ids('alice'), 'each ID once');
		self::assertSame(['files:alice'], $native->loads, 'one native read for the request, never another user\'s');
		self::assertTrue($set->isFavorite('bob', 99));
		self::assertSame(['files:alice', 'files:bob'], $native->loads);
	}

	/**
	 * After a change the next question reads the favorites again.
	 *
	 * @return void
	 */
	public function testForgetReadsAgain(): void {
		$native = new FakeFavorites();
		$native->favorites = ['alice' => [42]];
		$set = new FavoriteSet($native);
		self::assertTrue($set->isFavorite('alice', 42));
		$native->favorites['alice'] = [];
		self::assertTrue($set->isFavorite('alice', 42), 'the request keeps what it read');
		$set->forget('alice');
		self::assertFalse($set->isFavorite('alice', 42));
	}

	/**
	 * A store that fails, a missing tag store and an exception give an unknown state, never false.
	 *
	 * @return void
	 */
	public function testAnUnknownStateIsNullNeverFalse(): void {
		$native = new FakeFavorites();
		$native->favorites = ['alice' => [42]];
		$native->failing = ['alice'];
		self::assertSame([null, null], [(new FavoriteSet($native))->ids('alice'), (new FavoriteSet($native))->isFavorite('alice', 42)]);

		$missing = $this->createMock(ITagManager::class);
		$missing->method('load')->willReturn(null);
		self::assertNull((new FavoriteSet($missing))->isFavorite('alice', 42));

		$throwing = $this->createMock(ITagManager::class);
		$throwing->method('load')->willThrowException(new \RuntimeException('tag store down'));
		self::assertNull((new FavoriteSet($throwing))->isFavorite('alice', 42));
	}
}
