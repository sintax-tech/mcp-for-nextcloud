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
}
