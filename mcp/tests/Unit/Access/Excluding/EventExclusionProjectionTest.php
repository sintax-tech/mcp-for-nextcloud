<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionProjection};
use PHPUnit\Framework\TestCase;

/** Administrator-facing rows contain rule metadata only, including for personal records. */
final class EventExclusionProjectionTest extends TestCase {
	/** @return void UID, actor, owner, event title/date and participant data cannot enter the explicit projection. */
	public function testAdministrativeProjectionIsOpaqueForEveryLayer(): void {
		foreach ([EventExclusionIdentity::personal('SECRET-ACTOR', 'SECRET-UID'),
			EventExclusionIdentity::administrative('common', 'SECRET-UID', 'SECRET-OWNER'),
			EventExclusionIdentity::administrative('scheduled', 'SECRET-UID', null)] as $identity) {
			$row = EventExclusionProjection::administrative(str_repeat('a', 32), $identity, 1796120000);
			self::assertSame(['id', 'type', 'rules', 'createdAt'], array_keys($row));
			self::assertSame(str_repeat('a', 32), $row['id']);
			self::assertSame(1, $row['rules']);
			self::assertSame(1796120000, $row['createdAt'], 'rule creation time, not event time');
			self::assertStringNotContainsString('SECRET', json_encode($row, JSON_THROW_ON_ERROR));
		}
	}

	/** @return void An arbitrary identifier cannot become an administrative reference or a content lookup token. */
	public function testInvalidOpaqueReferenceIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		EventExclusionProjection::administrative('SECRET-UID', EventExclusionIdentity::personal('alice', 'uid'), 0);
	}

	/** @return void A bogus rule timestamp is not silently coerced to native content time. */
	public function testInvalidRuleCreationTimeIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		EventExclusionProjection::administrative(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), -1);
	}
}
