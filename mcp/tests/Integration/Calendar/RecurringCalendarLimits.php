<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use PHPUnit\Framework\Assert;

/** Published expansion ceilings tested against a real DAV object and the Sabre loaded by the pinned Nextcloud. */
final class RecurringCalendarLimits extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return void The public 366-day admission and the internal 500-occurrence refusal stay distinct and have no writes. */
	public function testPublishedWindowAndOccurrenceLimitsAreHonest(): void {
		$scene = $this->scene;
		$created = $scene->client->write('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Bounded endless proof',
			'start' => '2026-01-01', 'end' => '2026-01-02', 'allDay' => true, 'recurrence' => ['frequency' => 'DAILY']]);
		self::assertTrue($created->ok(), $created->describe());
		$uid = $created->json()['uid'];
		$before = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($created->json(), $before);
		$start = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$end = $start->modify('+501 days');
		$listed = $scene->client->tool('calendar_list_events', ['calendar' => $scene->calendar,
			'from' => $start->format(DATE_ATOM), 'to' => $end->format(DATE_ATOM)]);
		RecurringCalendarScene::assertRefused($listed, 'Calendar window exceeds the limit of 366 days.');
		// The public window check precedes expansion, so this internal ceiling cannot be reached by DAILY through
		// calendar_list_events. Exercise the production expander inside the real Nextcloud on the persisted DAV body,
		// without changing the API's 366-day contract or the expander's refusal into a fabricated truncated list.
		try {
			(new EventExpander())->occurrences($before['calendar'], $start, $end);
			self::fail('The production expander silently exceeded its published 500-occurrence limit');
		} catch (CalendarException $refusal) {
			self::assertSame('Limit of 500 occurrences per series reached; reduce the calendar window.', $refusal->getMessage());
		}
		self::assertSame($before['body'], $scene->get($uid)['body']);
		self::assertSame($before['etag'], $scene->get($uid)['etag']);
	}

	/** @return void COUNT 3500 persists and a native REPORT expands its inclusive last occurrence in a one-day window. */
	public function testCount3500LastOccurrenceIsReadThroughNativeReport(): void {
		$scene = $this->scene;
		$args = ['calendar' => $scene->calendar, 'summary' => 'Native COUNT ceiling', 'start' => '2026-01-01', 'end' => '2026-01-02',
			'allDay' => true, 'recurrence' => ['frequency' => 'DAILY', 'count' => 3500]];
		$plan = $scene->client->tool('calendar_create_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertCount(10, $plan->structured()['recurrence']['first']);
		self::assertTrue($plan->structured()['recurrence']['more']);
		self::assertSame([], $scene->objects($scene->calendar));
		$created = $scene->client->write('calendar_create_event', $args);
		self::assertTrue($created->ok(), $created->describe());
		$uid = $created->json()['uid'];
		$before = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($created->json(), $before);
		self::assertSame('FREQ=DAILY;COUNT=3500', (string)RecurringCalendarScene::master($before['calendar'])->RRULE);
		$last = (new DateTimeImmutable('2026-01-01T00:00:00Z'))->modify('+3499 days');
		self::assertSame([$last->format('Y-m-d')], $scene->expanded($uid,
			$last->format('Ymd\THis\Z'), $last->modify('+1 day')->format('Ymd\THis\Z')));
		self::assertSame($before['body'], $scene->get($uid)['body']);
	}
}
