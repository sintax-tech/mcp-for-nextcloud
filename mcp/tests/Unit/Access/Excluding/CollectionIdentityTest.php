<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\CollectionIdentity;
use PHPUnit\Framework\TestCase;

/** Collection identity never aliases regular calendars, subscriptions or boards. */
final class CollectionIdentityTest extends TestCase {
	/** @return void Native IDs share a numeric space but never a collection kind. */
	public function testKindsRemainDistinct(): void {
		$keys = [];
		foreach (['deck.board', 'calendar.collection', 'calendar.subscription'] as $kind) {
			$keys[] = (new CollectionIdentity($kind, '7'))->key();
		}
		self::assertSame(['deck.board:7', 'calendar.collection:7', 'calendar.subscription:7'], $keys);
	}

	/** @return void Ambiguous, negative, zero and overflowing IDs cannot become rules. */
	public function testInvalidIdentitiesAreRejected(): void {
		foreach (['0', '-7', '+7', '07', '7.0', ' 7', '', '999999999999999999999999'] as $id) {
			try {
				new CollectionIdentity('calendar.collection', $id);
				self::fail('Invalid identity was accepted: ' . $id);
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
		$this->expectException(InvalidArgumentException::class);
		new CollectionIdentity('calendar', '7');
	}
}
