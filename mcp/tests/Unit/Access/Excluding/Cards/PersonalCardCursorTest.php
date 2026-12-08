<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Cards\PersonalCardCursor;
use PHPUnit\Framework\TestCase;

/** A picker cursor is bounded navigation state, never permission or a cross-actor capability. */
final class PersonalCardCursorTest extends TestCase {
	/** @return void Cursor retains native timestamp and row offsets without adding an invented search tie breaker. */
	public function testContextAndNativeTimestampArePreserved(): void {
		$codec = new PersonalCardCursor();
		$first = $codec->open(null, 'alice/board7/search');
		self::assertSame(['page' => 1, 'stack' => 0, 'offset' => 0, 'stamp' => null], $first);
		$next = $codec->next('alice/board7/search', $first, 0, 0, 1234);
		self::assertLessThanOrEqual(256, strlen($next));
		self::assertSame(['page' => 2, 'stack' => 0, 'offset' => 0, 'stamp' => 1234], $codec->open($next, 'alice/board7/search'));
		$this->expectException(InvalidArgumentException::class);
		$codec->open($next, 'bob/board7/search');
	}

	/** @return void Native stack IDs are seek positions, independent of the ten-thousand-page ceiling. */
	public function testNativeStackIdIsNotConfusedWithAPageOffset(): void {
		$codec = new PersonalCardCursor();
		$next = $codec->next('own', $codec->open(null, 'own'), 30003, 0, null);
		self::assertSame(30003, $codec->open($next, 'own')['stack']);
	}

	/** @return void There is no navigation past page ten thousand, no oversized or malformed cursor. */
	public function testBoundsAreValidatedBeforeNativeCalls(): void {
		$codec = new PersonalCardCursor();
		self::assertNull($codec->next('own', ['page' => 10000, 'stack' => 0, 'offset' => 0, 'stamp' => null], 0, 0, null));
		foreach (['', str_repeat('x', 257), 'not-json'] as $cursor) {
			try { $codec->open($cursor, 'own'); self::fail('Invalid cursor accepted'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}
}
