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
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\CalendarNativeTimezone;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarEventPolicy, EventExpander};
use OCA\Mcp\Modules\Calendar\Presentation\OccurrenceIdentity;
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Platform\Dav\Calendar;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Floating native zones are resolved only when needed, without breaking users with unrelated malformed metadata. */
final class CalendarLazyTimezoneTest extends TestCase {
	/** @return void Valid native floating start retains its offset while recurrence identity is published in UTC. */
	public function testFloatingOutputContractKeepsNativeStartAndUtcIdentity(): void {
		$calendar = $this->calendar('America/Sao_Paulo'); $vcal = $this->event('20261201T090000');
		$zone = CalendarEventPolicy::timezone($calendar, $vcal, EventRuleSnapshot::fromRaw(null), 'alice');
		$item = (new EventExpander())->occurrences($vcal, new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-03T00:00:00Z'), $zone)[0];
		self::assertSame('2026-12-01T09:00:00-03:00', $item['start']->format(DATE_ATOM));
		$published = (new EventMapper())->toItem($item['event'], $item['start'], $item['end'], $calendar, Classification::FULL, $vcal->VEVENT);
		self::assertSame('2026-12-01T12:00:00.000Z', $published['start']);
		self::assertSame('2026-12-01T09:00:00Z', $published['recurrenceId']);
		self::assertSame('2026-12-01T09:00:00Z', OccurrenceIdentity::fields($item['event'], $vcal->VEVENT)['recurrenceId']);
	}

	/** @return void Bad floating metadata with no applicable occurrence rule preserves the prior UTC behavior. */
	public function testInvalidFloatingZoneWithoutRulesKeepsUtc(): void {
		self::assertSame('UTC', CalendarEventPolicy::timezone($this->calendar('Private/Unknown'), $this->event('20261201T090000'), EventRuleSnapshot::fromRaw(null), 'alice')->getName());
	}

	/** @return void A relevant occurrence rule requires exact floating identity and refuses an indeterminate native zone. */
	public function testInvalidFloatingZoneWithApplicableRuleCloses(): void {
		$id = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-12-01T09:00:00Z')));
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $id, 1)], []);
		$this->expectException(PolicyUnavailable::class);
		CalendarEventPolicy::timezone($this->calendar('Private/Unknown'), $this->event('20261201T090000'), EventRuleSnapshot::fromRaw($raw), 'alice');
	}

	/** @return void UTC and TZID events never inspect calendar-timezone, even when native metadata would throw. */
	public function testUtcNeverInvokesTheLazyResolver(): void {
		$calendar = new Calendar(1, 'personal', 'Personal', 'alice', 'principals/users/alice', true, '/calendar/', timezoneResolver: static function (): DateTimeZone { self::fail('UTC consulted calendar-timezone'); });
		$utc = $this->event('20261201T090000Z'); $tzid = $this->event('20261201T090000');
		$tzid->VEVENT->DTSTART['TZID'] = 'Europe/Berlin';
		foreach ([$utc, $tzid] as $object) self::assertSame('UTC', CalendarEventPolicy::timezone($calendar, $object, EventRuleSnapshot::fromRaw(null), 'alice')->getName());
	}

	/** @param string $tzid Native metadata. @return Calendar Deferred native property, never resolved by listing calendars. */
	private function calendar(string $tzid): Calendar {
		$property = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTIMEZONE\r\nTZID:$tzid\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";
		return new Calendar(1, 'personal', 'Personal', 'alice', 'principals/users/alice', true, '/calendar/', timezoneResolver: static fn (bool $required): DateTimeZone => CalendarNativeTimezone::resolve($property, $required));
	}

	/** @param string $start Native start, floating or UTC. @return \Sabre\VObject\Component\VCalendar Original finite series. */
	private function event(string $start): \Sabre\VObject\Component\VCalendar {
		return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:$start\r\nDURATION:PT1H\r\nRRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
	}
}
