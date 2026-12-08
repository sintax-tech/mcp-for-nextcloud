<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Deletion\CancellationReadback;
use OCA\Mcp\Modules\Calendar\Writing\SchedulingStatusProjection;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/** One shared projection ignores delivery annotations only, preserving participant decisions and unrelated data. */
final class SchedulingStatusProjectionTest extends TestCase {
	/** @return void A detached event loses delivery status on every participant, while RSVP, PARTSTAT and unknown parameters remain. */
	public function testEventProjectionOnlyStripsOrganizerAndAttendeeDeliveryStatus(): void {
		$calendar = self::calendar(); $original = $calendar->serialize(); $copy = clone $calendar->VEVENT;
		SchedulingStatusProjection::strip($copy);
		self::assertSame($original, $calendar->serialize());
		self::assertNull($copy->ORGANIZER['SCHEDULE-STATUS']);
		foreach ($copy->select('ATTENDEE') as $attendee) { self::assertNull($attendee['SCHEDULE-STATUS']); }
		self::assertSame('Owner', (string)$copy->ORGANIZER['CN']);
		self::assertSame('ACCEPTED', (string)$copy->ATTENDEE['PARTSTAT']);
		self::assertSame('TRUE', (string)$copy->ATTENDEE['RSVP']);
		self::assertSame('custom', (string)$copy->{'X-KEEP'}['SCHEDULE-STATUS']);
		self::assertSame($calendar->VEVENT->VALARM->serialize(), $copy->VALARM->serialize());
	}

	/** @return void Calendar projection includes every override and preserves root properties and the original object. */
	public function testCalendarProjectionIncludesEveryComponentWithoutChangingRootOrAlarms(): void {
		$calendar = self::calendar(); $original = $calendar->serialize(); $copy = clone $calendar;
		SchedulingStatusProjection::strip($copy);
		self::assertSame($original, $calendar->serialize());
		self::assertSame($calendar->{'X-ROOT'}->serialize(), $copy->{'X-ROOT'}->serialize());
		self::assertCount(2, $copy->select('VEVENT'));
		foreach ($copy->select('VEVENT') as $event) {
			self::assertNull($event->ORGANIZER['SCHEDULE-STATUS']);
			foreach ($event->select('ATTENDEE') as $attendee) { self::assertNull($attendee['SCHEDULE-STATUS']); }
		}
		self::assertSame($calendar->VEVENT->VALARM->serialize(), $copy->VEVENT->VALARM->serialize());
	}

	/** @return void Cancellation accepts delivery-only rewriting only when requested and still rejects changed participation. */
	public function testCancellationComparisonDoesNotHideOtherParticipantChanges(): void {
		$before = self::calendar(); $read = clone $before;
		$read->VEVENT->ATTENDEE['SCHEDULE-STATUS'] = '5.0';
		self::assertTrue(CancellationReadback::matches($before, $read, true));
		self::assertFalse(CancellationReadback::matches($before, $read, false));
		$read->VEVENT->ATTENDEE['PARTSTAT'] = 'DECLINED';
		self::assertFalse(CancellationReadback::matches($before, $read, true));
	}

	/** @return VCalendar Parsed master/override with deliberately unrelated status parameters. */
	private static function calendar(): VCalendar {
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Projection tests//EN\nX-ROOT;SCHEDULE-STATUS=root:kept\n"
			. "BEGIN:VEVENT\nUID:projection\nDTSTART:20261001T120000Z\nRRULE:FREQ=DAILY;COUNT=3\n"
			. "ORGANIZER;CN=Owner;SCHEDULE-STATUS=1.2:mailto:owner@example.invalid\n"
			. "ATTENDEE;PARTSTAT=ACCEPTED;RSVP=TRUE;SCHEDULE-STATUS=1.1:mailto:guest@example.invalid\n"
			. "ATTENDEE;SCHEDULE-STATUS=5.0:mailto:second@example.invalid\nX-KEEP;SCHEDULE-STATUS=custom:preserved\n"
			. "BEGIN:VALARM\nACTION:EMAIL\nTRIGGER:-PT5M\nATTENDEE;SCHEDULE-STATUS=alarm:mailto:alarm@example.invalid\nEND:VALARM\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:projection\nRECURRENCE-ID:20261002T120000Z\nDTSTART:20261002T140000Z\n"
			. "ORGANIZER;SCHEDULE-STATUS=1.1:mailto:owner@example.invalid\nATTENDEE;SCHEDULE-STATUS=1.2:mailto:guest@example.invalid\nEND:VEVENT\nEND:VCALENDAR\n";
		return Reader::read(str_replace("\n", "\r\n", $text));
	}
}
