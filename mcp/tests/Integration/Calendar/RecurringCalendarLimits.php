<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use PHPUnit\Framework\Assert;

/** Published expansion ceilings tested against a real DAV object and the Sabre loaded by the pinned Nextcloud. */
final class RecurringCalendarLimits extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return void The public window refuses more than 366 days without changing the stored series. */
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
		self::assertSame($before['body'], $scene->get($uid)['body']);
		self::assertSame($before['etag'], $scene->get($uid)['etag']);
	}

	/** @return void An imported hourly series lists exactly 500 entries, then refuses the 501st through the public API. */
	public function testImportedHourlySeriesReachesThePublicOccurrenceLimit(): void {
		$scene = $this->scene;
		$before = $scene->seed('hourly-limit', "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\n"
			. "DTSTART:20260101T000000Z\nDTEND:20260101T001000Z\nRRULE:FREQ=HOURLY\nEND:VEVENT");
		$start = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$args = ['calendar' => $scene->calendar, 'from' => $start->format(DATE_ATOM),
			'to' => $start->modify('+500 hours')->format(DATE_ATOM)];
		$accepted = $scene->client->tool('calendar_list_events', $args);
		self::assertTrue($accepted->ok(), $accepted->describe());
		self::assertCount(500, $accepted->json());
		self::assertSame('2026-01-01T00:00:00.000Z', $accepted->json()[0]['start']);
		self::assertSame($start->modify('+499 hours')->format('Y-m-d\TH:i:s.v\Z'), $accepted->json()[499]['start']);
		$args['to'] = $start->modify('+501 hours')->format(DATE_ATOM);
		RecurringCalendarScene::assertRefused($scene->client->tool('calendar_list_events', $args),
			'Limit of 500 occurrences per series reached; reduce the calendar window.');
		self::assertSame($before['body'], $scene->get('hourly-limit')['body']);
		self::assertSame($before['etag'], $scene->get('hourly-limit')['etag']);
	}

	/** @return void Cancelled MINUTELY instances reach the public iteration ceiling without first producing 501 visible entries. */
	public function testImportedMinutelySeriesReachesThePublicExpansionLimit(): void {
		$scene = $this->scene;
		$before = $scene->seed('minutely-limit', "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\n"
			. "DTSTART:20260101T000000Z\nDTEND:20260101T000030Z\nRRULE:FREQ=MINUTELY\nSTATUS:CANCELLED\nEND:VEVENT");
		$start = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$near = $scene->client->tool('calendar_list_events', ['calendar' => $scene->calendar,
			'from' => $start->format(DATE_ATOM), 'to' => $start->modify('+1 minute')->format(DATE_ATOM)]);
		self::assertTrue($near->ok(), $near->describe());
		self::assertSame([], $near->json());
		// Start the window at DTSTART so the native backend's range prefilter need not seek past its own 3500 cap.
		// Cancelled instances are discarded by the product expander; its 100000-step ceiling precedes any item cap.
		$far = $scene->client->tool('calendar_list_events', ['calendar' => $scene->calendar,
			'from' => $start->format(DATE_ATOM),
			'to' => $start->modify('+100002 minutes')->format(DATE_ATOM)]);
		RecurringCalendarScene::assertRefused($far, 'Occurrence expansion limit reached; reduce the calendar window.');
		self::assertSame($before['body'], $scene->get('minutely-limit')['body']);
		self::assertSame($before['etag'], $scene->get('minutely-limit')['etag']);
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
