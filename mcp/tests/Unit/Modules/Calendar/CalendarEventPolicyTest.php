<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Locating\CalendarEventPolicy;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Operation-local Calendar policy adapter: clone hidden series before iteration and compare original RID before counting. */
final class CalendarEventPolicyTest extends TestCase {
	/** @return void Series removal is actor-local, before expansion, and cannot mutate the original object. */
	public function testHiddenSeriesAreRemovedOnlyFromAReadClone(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20260101T000000Z\r\nRRULE:FREQ=HOURLY\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$original = $calendar->serialize();
		$snapshot = $this->snapshot(EventExclusionIdentity::personal('alice', 'uid'));
		self::assertCount(0, CalendarEventPolicy::visibleSeries($calendar, $snapshot, 'alice', 'owner')->select('VEVENT'));
		self::assertCount(1, CalendarEventPolicy::visibleSeries($calendar, $snapshot, 'bob', 'owner')->select('VEVENT'));
		self::assertSame($original, $calendar->serialize());
	}

	/** @return void A moved override is denied by its original RID, using native timezone rather than current DTSTART. */
	public function testPredicateUsesOriginalRidAndNativeTimezone(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nRECURRENCE-ID:20260101T100000\r\nDTSTART:20260102T150000\r\nDTEND:20260102T160000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$rid = OccurrenceRecurrenceId::instant(new \DateTimeImmutable('2026-01-01T13:00:00Z'));
		$snapshot = $this->snapshot(new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), $rid));
		$zone = new DateTimeZone('America/Sao_Paulo');
		self::assertFalse((CalendarEventPolicy::include($snapshot, 'alice', 'owner', $zone))($calendar->VEVENT));
		self::assertTrue((CalendarEventPolicy::include($snapshot, 'bob', 'owner', $zone))($calendar->VEVENT));
	}

	/** @return void Unresolvable temporal identity is unavailable, with no native literal/previous exception leak. */
	public function testIndeterminateNativeIdentityDoesNotBecomeAdmission(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		try { (CalendarEventPolicy::include(EventRuleSnapshot::fromRaw(null), 'alice', 'owner', new DateTimeZone('UTC')))($calendar->VEVENT); self::fail('Unknown native identity admitted'); }
		catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
	}

	/** @param \OCA\Mcp\Access\Excluding\Events\EventRuleIdentity $identity Complete strict rule. @return EventRuleSnapshot One operation policy. */
	private function snapshot(\OCA\Mcp\Access\Excluding\Events\EventRuleIdentity $identity): EventRuleSnapshot {
		return EventRuleSnapshot::fromRaw((new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []));
	}
}
