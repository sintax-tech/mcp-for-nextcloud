<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use PHPUnit\Framework\Assert;

/** Phase-one recurrence through MCP HTTP, independently expanded by CalDAV on each pinned server. */
final class RecurringCalendarPatterns extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return iterable<string, array{array<string, mixed>, list<string>, string, string}> Inputs, hand-checked starts and expansion window. */
	public static function patterns(): iterable {
		yield 'daily UNTIL and DATE EXDATE' => [
			['start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true,
				'recurrence' => ['frequency' => 'DAILY', 'until' => '2027-06-04', 'exceptDates' => ['2027-06-02']]],
			['2027-06-01', '2027-06-03', '2027-06-04'], '20270601T000000Z', '20270606T000000Z'];
		yield 'weekly COUNT TZID and DST' => [
			['start' => '2026-03-16T09:00:00+01:00', 'end' => '2026-03-16T10:00:00+01:00', 'timeZone' => 'Europe/Berlin',
				'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 4, 'exceptDates' => ['2026-03-23T09:00:00+01:00']]],
			['2026-03-16T08:00:00+00:00', '2026-03-30T07:00:00+00:00', '2026-04-06T07:00:00+00:00'], '20260315T000000Z', '20260408T000000Z'];
		yield 'two weekdays every two weeks' => [
			['start' => '2026-12-01T09:00:00-03:00', 'end' => '2026-12-01T10:00:00-03:00', 'timeZone' => 'America/Sao_Paulo',
				'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'byDay' => ['TU', 'TH'], 'count' => 4]],
			['2026-12-01T12:00:00+00:00', '2026-12-03T12:00:00+00:00', '2026-12-15T12:00:00+00:00', '2026-12-17T12:00:00+00:00'], '20261201T000000Z', '20261231T000000Z'];
		yield 'ordinal weekday every two months' => [
			['start' => '2026-12-01', 'end' => '2026-12-02', 'allDay' => true,
				'recurrence' => ['frequency' => 'MONTHLY', 'interval' => 2, 'byDay' => ['1TU'], 'count' => 3]],
			['2026-12-01', '2027-02-02', '2027-04-06'], '20261201T000000Z', '20270501T000000Z'];
		yield 'yearly inherited day skips February' => [
			['start' => '2026-01-31T09:00:00Z', 'end' => '2026-01-31T10:00:00Z', 'timeZone' => 'UTC',
				'recurrence' => ['frequency' => 'YEARLY', 'byMonth' => [1, 2], 'count' => 3]],
			['2026-01-31T09:00:00+00:00', '2027-01-31T09:00:00+00:00', '2028-01-31T09:00:00+00:00'], '20260101T000000Z', '20290101T000000Z'];
		yield 'RDATE DATE with exclusion' => [
			['start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true,
				'recurrence' => ['dates' => ['2027-06-03', '2027-06-09'], 'exceptDates' => ['2027-06-03']]],
			['2027-06-01', '2027-06-09'], '20270601T000000Z', '20270611T000000Z'];
		yield 'RDATE TZID crosses DST' => [
			['start' => '2026-03-16T09:00:00+01:00', 'end' => '2026-03-16T10:00:00+01:00', 'timeZone' => 'Europe/Berlin',
				'recurrence' => ['dates' => ['2026-03-23T09:00:00+01:00', '2026-03-30T09:00:00+02:00']]],
			['2026-03-16T08:00:00+00:00', '2026-03-23T08:00:00+00:00', '2026-03-30T07:00:00+00:00'], '20260315T000000Z', '20260401T000000Z'];
	}

	/**
	 * @param array<string, mixed> $dates Timing and recurrence sent by the MCP client.
	 * @param list<string> $expected Hand-checked civil days or UTC instants.
	 * @param string $start CalDAV expansion window start.
	 * @param string $end CalDAV expansion window end.
	 * @return void Preview has no effect, create persists one series and a duration edit keeps every effective start.
	 */
	public function testCreateAndDurationEditThroughRealCalDav(array $dates, array $expected, string $start, string $end): void {
		$scene = $this->scene;
		$args = ['calendar' => $scene->calendar, 'summary' => 'Native recurring proof', 'alarms' => [['minutesBefore' => 15]]] + $dates;
		$preview = $scene->client->tool('calendar_create_event', $args);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertTrue($preview->structured()['requiresConfirmation']);
		self::assertSame($expected, $preview->structured()['recurrence']['first']);
		self::assertFalse($preview->structured()['recurrence']['more']);
		self::assertSame([], $scene->objects($scene->calendar), 'Preview must not create a resource');
		$created = $scene->client->write('calendar_create_event', $args);
		self::assertTrue($created->ok(), $created->describe());
		$item = $created->json();
		$uid = $item['uid'];
		$before = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($item, $before);
		self::assertSame('applied', $item['alarmReceipt']['status']);
		self::assertCount(1, $scene->objects($scene->calendar), 'Occurrences belong to one DAV resource');
		self::assertSame($expected, $scene->expanded($uid, $start, $end));
		$master = RecurringCalendarScene::master($before['calendar']);
		self::assertSame((bool)($dates['allDay'] ?? false), !$master->DTSTART->hasTime());
		if (isset($dates['timeZone']) && $dates['timeZone'] !== 'UTC') {
			self::assertSame($dates['timeZone'], (string)$master->DTSTART['TZID']);
		}
		$allDay = (bool)($dates['allDay'] ?? false);
		$newEnd = (new \DateTimeImmutable($dates['end']))->modify($allDay ? '+1 day' : '+30 minutes')->format($allDay ? 'Y-m-d' : DATE_ATOM);
		$update = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $item['etag'], 'end' => $newEnd];
		$plan = $scene->client->tool('calendar_update_event', $update);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame($before['body'], $scene->get($uid)['body'], 'Duration preview is read-only');
		$updated = $scene->client->write('calendar_update_event', $update);
		self::assertTrue($updated->ok(), $updated->describe());
		$after = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($updated->json(), $after);
		self::assertSame($item['recurrence'], $updated->json()['recurrence']);
		self::assertSame($expected, $scene->expanded($uid, $start, $end));
		$newMaster = RecurringCalendarScene::master($after['calendar']);
		self::assertSame($master->VALARM->serialize(), $newMaster->VALARM->serialize());
		self::assertSame((int)(string)$master->SEQUENCE + 1, (int)(string)$newMaster->SEQUENCE);
		self::assertSame($newEnd, $newMaster->DTEND->getDateTime()->format($allDay ? 'Y-m-d' : DATE_ATOM));
	}

	/** @return void An unbounded series has a finite, explicitly partial plan without materializing infinite occurrences. */
	public function testEndlessSeriesPlanIsBoundedAndHasNoWrite(): void {
		$scene = $this->scene;
		$reply = $scene->client->tool('calendar_create_event', ['calendar' => $scene->calendar, 'summary' => 'Endless proof',
			'start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true, 'recurrence' => ['frequency' => 'DAILY']]);
		self::assertTrue($reply->ok(), $reply->describe());
		$series = $reply->structured()['recurrence'];
		self::assertCount(10, $series['first']);
		self::assertTrue($series['more']);
		self::assertFalse($series['ends']);
		self::assertContains('recurrence_samples', array_column($reply->structured()['warnings'], 'type'));
		self::assertSame([], $scene->objects($scene->calendar));
	}
}
