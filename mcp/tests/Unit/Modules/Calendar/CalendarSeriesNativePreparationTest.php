<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, PersonalEventQuery, PersonalEventSelection, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\CalendarSeriesNativePreparation;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Native facts are prepared once outside the policy mutex, without changing personal scope or original ICS. */
final class CalendarSeriesNativePreparationTest extends TestCase {
	/** @return void ORGANIZER never changes personal scope; native owner remains distinct from a sharee. */
	public function testFreshOriginalFactsRetainOwnerAndStablePersonalKey(): void {
		$selection = $this->selection();
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T120000Z\r\nORGANIZER:mailto:owner@example.test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$raw = $calendar->serialize();
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::once())->method('read')->with('alice', $selection)->willReturn(new PersonalEventSnapshot('native-owner', $calendar, new DateTimeZone('UTC')));
		$preparation = new CalendarSeriesNativePreparation($source);
		self::assertSame('series', $preparation->family());
		$context = $preparation->prepare('alice', $selection);
		self::assertSame('native-owner', $context->ownerId);
		self::assertTrue($context->scheduled);
		self::assertNull($context->rid);
		self::assertSame(EventExclusionIdentity::personal('alice', 'uid')->key(), $context->key());
		self::assertSame($raw, $calendar->serialize());
	}

	/** @return void Changed UID is unavailable; indeterminate native errors have no private exception chain. */
	public function testChangedUidAndNativeFailuresAreSanitized(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:replaced\r\nDTSTART:20261201T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$source->method('read')->willReturn(new PersonalEventSnapshot('owner', $calendar, new DateTimeZone('UTC')));
		try { (new CalendarSeriesNativePreparation($source))->prepare('alice', $this->selection()); self::fail('Changed UID accepted'); }
		catch (InvalidArgumentException $error) { self::assertNull($error->getPrevious()); }
		$broken = $this->createMock(PersonalEventSource::class);
		$broken->method('read')->willThrowException(new \RuntimeException('private-uid-private-owner'));
		try { (new CalendarSeriesNativePreparation($broken))->prepare('alice', $this->selection()); self::fail('Native failure accepted'); }
		catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private-uid', $error->getMessage());
		}
	}

	/** @return PersonalEventSelection Exact session-native object inside the N5 window. */
	private function selection(): PersonalEventSelection {
		return new PersonalEventSelection('shared', 'event.ics', 'uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z')));
	}
}
