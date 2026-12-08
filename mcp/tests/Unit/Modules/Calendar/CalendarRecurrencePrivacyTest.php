<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Locating\CalendarEventPolicy;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use OCA\Mcp\Modules\Calendar\Presentation\OccurrenceIdentity;
use Sabre\VObject\Reader;

/** Master recurrence metadata cannot distinguish a protected occurrence from a native exclusion. */
final class CalendarRecurrencePrivacyTest extends TestCase {
	/** @return void RRULE and RDATE projections match native EXDATE bytes without mutating the stored series. */
	public function testProtectedDatesProjectExactlyLikeNativeExclusions(): void {
		foreach (['RRULE:FREQ=DAILY;COUNT=3', 'RDATE:20261202T090000Z,20261203T090000Z'] as $repetition) {
			$object = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T090000Z\r\n$repetition\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
			$before = $object->serialize();
			$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-12-02T09:00:00Z')));
			$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
			$native = clone $object; $native->VEVENT->add('EXDATE', '20261202T090000Z');
			if (isset($native->VEVENT->RDATE)) $native->VEVENT->RDATE->setValue('20261203T090000Z');
			$projected = CalendarEventPolicy::projectSource($object->VEVENT, EventRuleSnapshot::fromRaw($raw), 'alice', 'owner', new DateTimeZone('UTC'));
			self::assertSame(json_encode(RecurrencePlan::stored($native->VEVENT)), json_encode(RecurrencePlan::stored($projected)));
			self::assertSame($before, $object->serialize());
			self::assertSame(RecurrencePlan::stored($object->VEVENT), RecurrencePlan::stored(CalendarEventPolicy::projectSource($object->VEVENT, EventRuleSnapshot::fromRaw($raw), 'bob', 'owner', new DateTimeZone('UTC'))));
		}
	}
	/** @return iterable<string,array{string,string,string,string,string,string}> Native DATE/TZID/floating representations and exact canonical identity. */
	public static function nativeForms(): iterable {
		yield 'DATE' => ['DTSTART;VALUE=DATE:20261201', 'RDATE;VALUE=DATE:20261202,20261203', 'RDATE;VALUE=DATE:20261203', 'EXDATE;VALUE=DATE:20261202', 'date:20261202', 'UTC'];
		yield 'TZID after DST' => ['DTSTART;TZID=America/New_York:20260307T090000', 'RDATE;TZID=America/New_York:20260309T090000,20260310T090000', 'RDATE;TZID=America/New_York:20260310T090000', 'EXDATE;TZID=America/New_York:20260309T090000', '2026-03-09T13:00:00Z', 'America/New_York'];
		yield 'floating' => ['DTSTART:20261201T090000', 'RDATE:20261202T090000,20261203T090000', 'RDATE:20261203T090000', 'EXDATE:20261202T090000', '2026-12-02T12:00:00Z', 'America/Sao_Paulo'];
	}

	/** @param string $start Native start. @param string $dates Original RDATE. @param string $kept Remaining RDATE.
	 * @param string $exdate Native exclusion. @param string $key Exact policy RID. @param string $zone Native calendar zone.
	 * @return void Projection matches native exclusion byte for byte, is idempotent, and never mixes DATE with instants.
	 */
	#[DataProvider('nativeForms')]
	public function testNativeProjectionPreservesCivilTypeAndTimezone(string $start, string $dates, string $kept, string $exdate, string $key, string $zone): void {
		$body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\n$start\r\nRRULE:FREQ=DAILY;COUNT=4\r\n%s\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$object = Reader::read(sprintf($body, $dates)); $native = Reader::read(sprintf($body, $kept . "\r\n" . $exdate));
		$rid = str_starts_with($key, 'date:') ? OccurrenceRecurrenceId::date(substr($key, 5)) : OccurrenceRecurrenceId::instant(new DateTimeImmutable($key));
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), $rid);
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		$policy = EventRuleSnapshot::fromRaw($raw); $before = $object->serialize();
		$projected = CalendarEventPolicy::projectSource($object->VEVENT, $policy, 'alice', 'owner', new DateTimeZone($zone));
		self::assertSame(json_encode(RecurrencePlan::stored($native->VEVENT)), json_encode(RecurrencePlan::stored($projected)));
		self::assertSame(RecurrencePlan::stored($projected), RecurrencePlan::stored(CalendarEventPolicy::projectSource($projected, $policy, 'alice', 'owner', new DateTimeZone($zone))));
		self::assertSame($before, $object->serialize());
	}

	/** @return void The full visible master still identifies an unprotected moved override after recurrence projection. */
	public function testProjectionPreservesMovedOverrideIdentityAndOtherComponents(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T090000Z\r\nRRULE:FREQ=DAILY;COUNT=4\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:uid\r\nRECURRENCE-ID:20261203T090000Z\r\nDTSTART:20261204T140000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$before = $calendar->serialize(); $events = array_values($calendar->select('VEVENT'));
		$id = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-12-02T09:00:00Z')));
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $id, 1)], []);
		$master = CalendarEventPolicy::projectSource($events[0], EventRuleSnapshot::fromRaw($raw), 'alice', 'owner', new DateTimeZone('UTC'));
		$fields = OccurrenceIdentity::fields($events[1], $master);
		self::assertTrue($fields['exception']); self::assertSame('2026-12-03T09:00:00Z', $fields['recurrenceId']);
		self::assertSame($before, $calendar->serialize());
	}

	/** @return void Native PERIOD values keep their exact duration and cannot make a related protected RID break the listing. */
	public function testNativePeriodMetadataRemainsIntactWhenProjectingAnExclusion(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T090000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nRDATE;VALUE=PERIOD:20261202T090000Z/PT2H\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$id = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-12-02T09:00:00Z')));
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $id, 1)], []);
		$native = clone $calendar; $native->VEVENT->add('EXDATE', '20261202T090000Z');
		$projected = CalendarEventPolicy::projectSource($calendar->VEVENT, EventRuleSnapshot::fromRaw($raw), 'alice', 'owner', new DateTimeZone('UTC'));
		self::assertSame(RecurrencePlan::stored($native->VEVENT), RecurrencePlan::stored($projected));
		self::assertSame($calendar->VEVENT->RDATE->serialize(), $projected->RDATE->serialize());
	}

}
