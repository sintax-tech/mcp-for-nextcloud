<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use PHPUnit\Framework\Assert;

/** External series retain their changed occurrences, extension properties and native timezone semantics. */
final class RecurringCalendarImports extends Assert {
	/** @param RecurringCalendarScene $scene Disposable actors owned and cleaned by the focal test. */
	public function __construct(private RecurringCalendarScene $scene) {}

	/** @return iterable<string, array{bool}> Both RECURRENCE-ID value types, stored before the master. */
	public static function types(): iterable {
		yield 'DATE' => [true];
		yield 'TZID DATE-TIME across DST' => [false];
	}

	/**
	 * @param bool $allDay Whether the external series and its RID are DATE rather than TZID DATE-TIME.
	 * @return void Native readback, including raw override bytes, survives a rule replacement and explicit EXDATE clear.
	 */
	public function testOverrideBeforeMasterStaysByteForByte(bool $allDay): void {
		$scene = $this->scene;
		$uid = 'external-series';
		$parameter = $allDay ? ';VALUE=DATE' : ';TZID=Europe/Berlin';
		$time = $allDay ? '' : 'T090000';
		$override = "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260301T120000Z\nSEQUENCE:7\nRECURRENCE-ID$parameter:20260323$time\n"
			. "DTSTART$parameter:20260323" . ($allDay ? '' : 'T110000') . "\nDTEND$parameter:" . ($allDay ? '20260324' : '20260323T120000')
			. "\nSUMMARY:External moved instance\nX-CLIENT-OVERRIDE;X-ORIGIN=external:kept\nBEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT20M\nDESCRIPTION:Override reminder\nEND:VALARM\nEND:VEVENT";
		$master = "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260301T120000Z\nSEQUENCE:4\nDTSTART$parameter:20260316$time\n"
			. "DTEND$parameter:" . ($allDay ? '20260317' : '20260316T100000')
			. "\nSUMMARY:External master\nRRULE:FREQ=WEEKLY;COUNT=6;BYDAY=MO\nEXDATE$parameter:20260330$time"
			. "\nX-CLIENT-MASTER;X-ORIGIN=external:kept\nBEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT15M\nDESCRIPTION:Master reminder\nEND:VALARM\nEND:VEVENT";
		$before = $scene->seed($uid, $override . "\n" . $master);
		self::assertTrue(isset($before['calendar']->VEVENT->{'RECURRENCE-ID'}), 'Fixture really stores the override first');
		$rawOverride = self::overrideBytes($before['body']);
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $before['etag'],
			'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 5]];
		$plan = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertSame('External master', $plan->structured()['before']['summary']);
		self::assertSame(1, $plan->structured()['recurrence']['changedOccurrences']);
		self::assertSame($before['body'], $scene->get($uid)['body']);
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($reply->json(), $after);
		self::assertSame('External master', $reply->json()['summary']);
		self::assertSame($rawOverride, self::overrideBytes($after['body']), 'Raw stored VEVENT block, not a semantic fingerprint');
		self::assertCount(2, $after['calendar']->select('VEVENT'));
		$oldMaster = RecurringCalendarScene::master($before['calendar']);
		$newMaster = RecurringCalendarScene::master($after['calendar']);
		self::assertSame($oldMaster->{'X-CLIENT-MASTER'}->serialize(), $newMaster->{'X-CLIENT-MASTER'}->serialize());
		self::assertSame($oldMaster->VALARM->serialize(), $newMaster->VALARM->serialize());
		self::assertSame($oldMaster->EXDATE->serialize(), $newMaster->EXDATE->serialize());
		self::assertSame(5, (int)(string)$newMaster->SEQUENCE);
		$expected = $allDay ? ['2026-03-16', '2026-03-23', '2026-04-06', '2026-04-13']
			: ['2026-03-16T08:00:00+00:00', '2026-03-23T10:00:00+00:00', '2026-04-06T07:00:00+00:00', '2026-04-13T07:00:00+00:00'];
		self::assertSame($expected, $scene->expanded($uid, '20260315T000000Z', '20260422T000000Z'));
		$clear = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $reply->json()['etag'],
			'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 5, 'exceptDates' => []]];
		$reply = $scene->client->write('calendar_update_event', $clear);
		self::assertTrue($reply->ok(), $reply->describe());
		$cleared = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($reply->json(), $cleared);
		self::assertSame([], $reply->json()['recurrence']['exceptDates']);
		self::assertFalse(isset(RecurringCalendarScene::master($cleared['calendar'])->EXDATE));
		self::assertSame($rawOverride, self::overrideBytes($cleared['body']));
		$expected[] = $allDay ? '2026-03-30' : '2026-03-30T07:00:00+00:00';
		sort($expected);
		self::assertSame($expected, $scene->expanded($uid, '20260315T000000Z', '20260422T000000Z'));
		// A replacement that drops the original RID must refuse before any PUT, retaining the whole resource.
		$refused = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid,
			'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 1]]);
		RecurringCalendarScene::assertRefused($refused,
			'Conflict: Some changed occurrences of this series would no longer fall on its new dates; move or remove them first, or keep the dates.');
		self::assertSame($cleared['body'], $scene->get($uid)['body']);
		self::assertSame($cleared['etag'], $scene->get($uid)['etag']);
	}

	/** @return iterable<string, array{string, bool}> Alias and explicit transition to UTC. */
	public static function zones(): iterable {
		yield 'Windows remains local' => ['Tokyo Standard Time', false];
		yield 'Windows becomes UTC' => ['Tokyo Standard Time', true];
		yield 'IANA becomes UTC' => ['Asia/Tokyo', true];
	}

	/**
	 * @param string $zone Imported TZID whose local day differs from its UTC day.
	 * @param bool $utc Whether this edit explicitly changes DTSTART to UTC as well as the recurrence.
	 * @return void The BYMONTHDAY of a new annual rule derives from the current DTSTART, including after a zone change.
	 */
	public function testImportedZoneAndExplicitUtcHaveDifferentAnchorDays(string $zone, bool $utc): void {
		$scene = $this->scene;
		$uid = 'timezone-series';
		$before = $scene->seed($uid, "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\nSUMMARY:Timezone proof\n"
			. "DTSTART;TZID=$zone:20260131T003000\nDTEND;TZID=$zone:20260131T013000\nRRULE:FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=31\nEND:VEVENT");
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'etag' => $before['etag'],
			'recurrence' => ['frequency' => 'YEARLY', 'count' => 3, 'byMonth' => [1, 2]]];
		if ($utc) { $args['timeZone'] = 'UTC'; }
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($reply->json(), $after);
		$master = RecurringCalendarScene::master($after['calendar']);
		self::assertSame('FREQ=YEARLY;COUNT=3;BYMONTH=1,2;BYMONTHDAY=' . ($utc ? '30' : '31'), (string)$master->RRULE);
		self::assertSame($utc ? '20260130T153000Z' : '20260131T003000', $master->DTSTART->getValue());
		$expected = ['2026-01-30T15:30:00+00:00', '2027-01-30T15:30:00+00:00', '2028-01-30T15:30:00+00:00'];
		self::assertSame($expected, $scene->expanded($uid, '20260101T000000Z', '20290101T000000Z'));
	}

	/** @return void Editing only the duration never normalizes a surprising but native imported RRULE. */
	public function testDurationKeepsTheNativeImportedImplicitYearlyRule(): void {
		$scene = $this->scene;
		$uid = 'implicit-yearly';
		$before = $scene->seed($uid, "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260101T000000Z\nSUMMARY:Imported yearly\n"
			. "DTSTART;TZID=America/Sao_Paulo:20260131T090000\nDTEND;TZID=America/Sao_Paulo:20260131T100000\nRRULE:FREQ=YEARLY;COUNT=4;BYMONTH=1,2\nEND:VEVENT");
		$expected = ['2026-01-31T12:00:00+00:00', '2026-03-03T12:00:00+00:00', '2027-01-03T12:00:00+00:00', '2027-02-03T12:00:00+00:00'];
		self::assertSame($expected, $scene->expanded($uid, '20260101T000000Z', '20280101T000000Z'));
		$reply = $scene->client->write('calendar_update_event', ['calendar' => $scene->calendar, 'uid' => $uid,
			'end' => '2026-01-31T11:00:00-03:00', 'etag' => $before['etag']]);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($reply->json(), $after);
		self::assertSame('FREQ=YEARLY;COUNT=4;BYMONTH=1,2', (string)RecurringCalendarScene::master($after['calendar'])->RRULE);
		self::assertSame($expected, $scene->expanded($uid, '20260101T000000Z', '20280101T000000Z'));
	}

	/**
	 * @param bool $allDay Whether RDATE and EXDATE carry DATE values rather than zoned times.
	 * @return void An imported RDATE series is replaced through MCP, omitting EXDATE preserves it and [] explicitly clears it.
	 */
	public function testImportedExtraDatesCanBeReplacedAndExclusionsCleared(bool $allDay): void {
		$scene = $this->scene;
		$parameter = $allDay ? ';VALUE=DATE' : ';TZID=Europe/Berlin';
		$time = $allDay ? '' : 'T090000';
		$before = $scene->seed('extra-dates', "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20260301T000000Z\nSUMMARY:Imported dates\n"
			. "DTSTART$parameter:20260316$time\nDTEND$parameter:" . ($allDay ? '20260317' : '20260316T100000')
			. "\nRDATE$parameter:20260323$time,20260330$time\nEXDATE$parameter:20260323$time\nEND:VEVENT");
		$dates = $allDay ? ['2026-03-23', '2026-04-06'] : ['2026-03-23T09:00:00+01:00', '2026-04-06T09:00:00+02:00'];
		$args = ['calendar' => $scene->calendar, 'uid' => 'extra-dates', 'etag' => $before['etag'], 'recurrence' => ['dates' => $dates]];
		$preview = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertSame($before['body'], $scene->get('extra-dates')['body']);
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get('extra-dates');
		RecurringCalendarScene::assertReceipt($reply->json(), $after);
		self::assertCount(1, RecurringCalendarScene::master($after['calendar'])->select('RDATE'));
		self::assertFalse(isset(RecurringCalendarScene::master($after['calendar'])->RRULE));
		$expected = $allDay ? ['2026-03-16', '2026-04-06'] : ['2026-03-16T08:00:00+00:00', '2026-04-06T07:00:00+00:00'];
		self::assertSame($expected, $scene->expanded('extra-dates', '20260315T000000Z', '20260408T000000Z'));
		$args['etag'] = $reply->json()['etag'];
		$args['recurrence']['exceptDates'] = [];
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		RecurringCalendarScene::assertReceipt($reply->json(), $scene->get('extra-dates'));
		$expected[] = $allDay ? '2026-03-23' : '2026-03-23T08:00:00+00:00';
		sort($expected);
		self::assertSame($expected, $scene->expanded('extra-dates', '20260315T000000Z', '20260408T000000Z'));
	}

	/** @return void A valid external RRULE+RDATE object follows native RDATE precedence, and a duration-only edit preserves both. */
	public function testImportedRuleAndDatesFollowNativePrecedenceWithoutRewriting(): void {
		$scene = $this->scene;
		$uid = 'mixed-native-repetition';
		$before = $scene->seed($uid, "BEGIN:VEVENT\nUID:{uid}\nDTSTAMP:20300101T000000Z\nSUMMARY:Mixed external recurrence\n"
			. "DTSTART;VALUE=DATE:20300101\nDTEND;VALUE=DATE:20300102\nRRULE:FREQ=DAILY;COUNT=5\nRDATE;VALUE=DATE:20300103,20300108\nEND:VEVENT");
		$expected = ['2030-01-01', '2030-01-03', '2030-01-08'];
		self::assertSame($expected, $scene->expanded($uid, '20300101T000000Z', '20300110T000000Z'),
			'Native Sabre uses RDATE instead of the daily RRULE, including an extra date after COUNT would end');
		$listArgs = ['calendar' => $scene->calendar, 'from' => '2030-01-01', 'to' => '2030-01-10'];
		$listed = $scene->client->tool('calendar_list_events', $listArgs);
		self::assertTrue($listed->ok(), $listed->describe());
		self::assertSame($expected, array_column($listed->json(), 'start'));
		self::assertSame(array_fill(0, 3, 'RRULE+RDATE'), array_column($listed->json(), 'recurrenceSource'));
		$args = ['calendar' => $scene->calendar, 'uid' => $uid, 'end' => '2030-01-03', 'etag' => $before['etag']];
		$preview = $scene->client->tool('calendar_update_event', $args);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertSame($before['body'], $scene->get($uid)['body']);
		$reply = $scene->client->write('calendar_update_event', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$after = $scene->get($uid);
		RecurringCalendarScene::assertReceipt($reply->json(), $after);
		$oldMaster = RecurringCalendarScene::master($before['calendar']);
		$newMaster = RecurringCalendarScene::master($after['calendar']);
		self::assertSame($oldMaster->RRULE->serialize(), $newMaster->RRULE->serialize());
		self::assertSame($oldMaster->RDATE->serialize(), $newMaster->RDATE->serialize());
		self::assertSame('20300103', $newMaster->DTEND->getValue());
		self::assertSame($expected, $scene->expanded($uid, '20300101T000000Z', '20300110T000000Z'));
		$listed = $scene->client->tool('calendar_list_events', $listArgs);
		self::assertTrue($listed->ok(), $listed->describe());
		self::assertSame($expected, array_column($listed->json(), 'start'));
		self::assertSame(array_fill(0, 3, 'RRULE+RDATE'), array_column($listed->json(), 'recurrenceSource'));
	}

	/**
	 * @param string $ics Raw post-plugin GET response.
	 * @return string Exactly one override block, including its original folding and line endings.
	 */
	private static function overrideBytes(string $ics): string {
		preg_match_all('/BEGIN:VEVENT\r\n.*?END:VEVENT\r\n/s', $ics, $matches);
		$blocks = array_values(array_filter($matches[0], static fn (string $block): bool => str_contains($block, "\r\nRECURRENCE-ID")));
		self::assertCount(1, $blocks);
		return $blocks[0];
	}
}
