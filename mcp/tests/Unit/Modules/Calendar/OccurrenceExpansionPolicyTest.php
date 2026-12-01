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
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Reader;

/** Native expansion composes with one occurrence-policy snapshot before visible item limits and output projection. */
final class OccurrenceExpansionPolicyTest extends TestCase {
	/** @return void Hidden native instances do not exhaust the admitted-occurrence cap. */
	public function testProtectedOccurrencesAreRemovedBeforeTheFiveHundredItemLimit(): void {
		$calendar = $this->calendar("DTSTART:20270101T090000Z\r\nDTEND:20270101T100000Z\r\nRRULE:FREQ=DAILY;COUNT=502\r\n");
		$before = $calendar->serialize();
		$rules = [];
		foreach (['2027-01-01T09:00:00Z', '2027-01-02T09:00:00Z', '2027-01-03T09:00:00Z'] as $date) {
			$rules[] = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'series-uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable($date)));
		}
		$items = $this->expand($calendar, $this->policy($rules), 'alice', 'native-owner', '2027-01-01', '2029-01-01');
		self::assertCount(499, $items);
		self::assertSame('2027-01-04T09:00:00+00:00', $items[0]['start']->format('c'));
		self::assertSame($before, $calendar->serialize());
	}

	/** @return void One actor's original RID denial follows a moved override while another participant sees every instance. */
	public function testMovedOverrideIsHiddenByOriginalRidWithoutHidingAnotherParticipant(): void {
		$override = "BEGIN:VEVENT\r\nUID:series-uid\r\nRECURRENCE-ID:20270102T090000Z\r\nDTSTART:20270104T170000Z\r\nDTEND:20270104T180000Z\r\nSUMMARY:Hidden moved appointment\r\nEND:VEVENT\r\n";
		$calendar = $this->calendar("DTSTART:20270101T090000Z\r\nDTEND:20270101T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\n", $override);
		$before = $calendar->serialize();
		$policy = $this->policy([new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'series-uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-01-02T09:00:00Z')))]);
		$own = $this->expand($calendar, $policy, 'alice', 'native-owner', '2027-01-01', '2027-01-06');
		$other = $this->expand($calendar, $policy, 'bob', 'native-owner', '2027-01-01', '2027-01-06');
		self::assertCount(2, $own);
		self::assertCount(3, $other);
		self::assertNotContains('Hidden moved appointment', array_map(static fn (array $item): string => (string)($item['event']->SUMMARY ?? ''), $own));
		self::assertContains('Hidden moved appointment', array_map(static fn (array $item): string => (string)($item['event']->SUMMARY ?? ''), $other));
		self::assertSame($before, $calendar->serialize());
	}

	/** @return void A global administrative rule hides a matching copied RID without requiring native ORGANIZER on the copy. */
	public function testGlobalSchedulingRuleAppliesToCopiedCalendarWithoutOrganizer(): void {
		$calendar = $this->calendar("DTSTART;VALUE=DATE:20270101\r\nDTEND;VALUE=DATE:20270102\r\nRRULE:FREQ=DAILY;COUNT=3\r\n");
		$policy = $this->policy([new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'series-uid', null), OccurrenceRecurrenceId::date('20270102'))]);
		$items = $this->expand($calendar, $policy, 'bob', 'unrelated-copy-owner', '2027-01-01', '2027-01-05');
		self::assertCount(2, $items);
		self::assertSame(['2027-01-01', '2027-01-03'], array_map(static fn (array $item): string => $item['start']->format('Y-m-d'), $items));
	}

	/** @param VCalendar $calendar Native source. @param EventRuleSnapshot $policy One complete immutable operation snapshot.
	 * @param string $actor Operation actor. @param string $owner Native owner. @param string $from Test window start. @param string $to Test window end.
	 * @return array Native admitted occurrences; this composition does not implement a recurrence or policy engine.
	 */
	private function expand(VCalendar $calendar, EventRuleSnapshot $policy, string $actor, string $owner, string $from, string $to): array {
		$ids = new OccurrenceRecurrenceIdReader();
		$zone = new DateTimeZone('UTC');
		return (new EventExpander())->occurrences($calendar, new DateTimeImmutable($from . 'T00:00:00Z'), new DateTimeImmutable($to . 'T00:00:00Z'), $zone,
			static fn (VEvent $event): bool => !$policy->excludesOccurrence($actor, $owner, (string)$event->UID, $ids->fromEvent($event, $zone)));
	}

	/** @param array $identities Complete bounded rules. @return EventRuleSnapshot Real codec/document/matchers, never a mocked verdict. */
	private function policy(array $identities): EventRuleSnapshot {
		$rules = [];
		foreach ($identities as $index => $identity) $rules[] = new EventExclusionRule(str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT), $identity, 1);
		return EventRuleSnapshot::fromRaw((new EventRuleDocument(EventRuleRegistry::calendar()))->encode($rules, []));
	}

	/** @param string $properties Original master properties. @param string $override Optional native override. @return VCalendar Unexpanded native source. */
	private function calendar(string $properties, string $override = ''): VCalendar {
		return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Occurrence expansion policy//EN\r\nBEGIN:VEVENT\r\nUID:series-uid\r\nDTSTAMP:20260101T000000Z\r\n$properties" . "END:VEVENT\r\n$override" . "END:VCALENDAR\r\n");
	}
}
