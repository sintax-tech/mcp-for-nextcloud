<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use PHPUnit\Framework\TestCase;

/** An administrative input never infers content, and a personal key never becomes global. */
final class EventExclusionIdentityTest extends TestCase {
	/** @return void Actor+UID stays distinct from every administrative scope with the same bytes. */
	public function testPersonalAndAdministrativeIdentitiesCannotCollide(): void {
		$personal = EventExclusionIdentity::personal('alice', 'meeting@example.test');
		$common = EventExclusionIdentity::administrative('common', 'meeting@example.test', 'alice');
		$scheduled = EventExclusionIdentity::administrative('scheduled', 'meeting@example.test', null);
		self::assertSame('alice', $personal->subjectId);
		self::assertNull($scheduled->subjectId);
		self::assertCount(3, array_unique([$personal->key(), $common->key(), $scheduled->key()]));
		self::assertNotSame($personal->key(), EventExclusionIdentity::personal('ALICE', 'meeting@example.test')->key());
		self::assertNotSame($personal->key(), EventExclusionIdentity::personal('alice', 'Meeting@example.test')->key());
	}

	/** @return void Type is explicit; common requires its owner and scheduled cannot carry one. */
	public function testAdministrativeInputIsExactAndDoesNotGuessAType(): void {
		foreach ([['common', null], ['common', ''], ['scheduled', 'alice'], ['organizer', null], ['', null]] as [$type, $owner]) {
			try {
				EventExclusionIdentity::administrative($type, 'meeting@example.test', $owner);
				self::fail('Ambiguous administrative input accepted');
			} catch (InvalidArgumentException $error) {
				self::assertNull($error->getPrevious());
				self::assertStringNotContainsString('meeting@example.test', $error->getMessage());
			}
		}
	}

	/** @return void Exact Unicode and punctuation survive without delimiter or normalization collisions. */
	public function testOpaqueUidAndSubjectBytesStayExact(): void {
		$a = EventExclusionIdentity::personal('a:b', 'c');
		$b = EventExclusionIdentity::personal('a', 'b:c');
		self::assertNotSame($a->key(), $b->key());
		self::assertSame('reunião+é@example.test', EventExclusionIdentity::personal('dono', 'reunião+é@example.test')->uid);
		self::assertSame(64, strlen($a->key()));
	}

	/** @return void Invalid identities have a generic error which contains neither UID nor subject. */
	public function testInvalidIdentifiersAreRefusedWithoutEchoingThem(): void {
		foreach (['', "secret\0uid", "invalid\xff"] as $uid) {
			try {
				EventExclusionIdentity::personal('alice', $uid);
				self::fail('Invalid UID accepted');
			} catch (InvalidArgumentException $error) {
				self::assertStringNotContainsString('secret', $error->getMessage());
			}
		}
	}
}
