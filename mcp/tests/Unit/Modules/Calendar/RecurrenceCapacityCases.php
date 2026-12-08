<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

/** Hand-checked boundaries of native indexing, shared with the real-server integration proof. */
final class RecurrenceCapacityCases {
	/** Static test data only. */
	private function __construct() {}

	/** @return iterable<string, array{string, bool, bool}> Serialized input and whether NC34/35 index it successfully. */
	public static function boundaries(): iterable {
		yield '3499 effective COUNT' => [self::calendar('RRULE:FREQ=DAILY;COUNT=3499'), true, true];
		yield '3500 effective COUNT' => [self::calendar('RRULE:FREQ=DAILY;COUNT=3500'), false, true];
		yield 'COUNT 3500 minus one EXDATE' => [self::calendar("RRULE:FREQ=DAILY;COUNT=3500\nEXDATE;VALUE=DATE:20260102"), true, true];
		yield '3499 UNTIL' => [self::calendar('RRULE:FREQ=DAILY;UNTIL=20350731'), true, true];
		yield '3500 UNTIL' => [self::calendar('RRULE:FREQ=DAILY;UNTIL=20350801'), false, true];
		yield 'COUNT 3500 crosses native 2038 sentinel' => [self::calendar('RRULE:FREQ=DAILY;COUNT=3500', '20371230'), true, true];
		yield 'infinite rule' => [self::calendar('RRULE:FREQ=DAILY'), true, true];
		$dates = [];
		$start = new \DateTimeImmutable('2026-01-01T00:00:00Z');
		for ($i = 1; $i < 3500; ++$i) { $dates[] = $start->modify('+' . $i . ' days')->format('Ymd'); }
		yield '3500 RDATE without override' => [self::calendar('RDATE;VALUE=DATE:' . implode(',', $dates)), true, true];
		yield '3499 RDATE with override' => [self::calendar('RDATE;VALUE=DATE:' . implode(',', array_slice($dates, 0, -1)), '20260101', true), true, true];
		yield '3500 RDATE with override' => [self::calendar('RDATE;VALUE=DATE:' . implode(',', $dates), '20260101', true), false, true];
	}

	/** @param string $repetition Native recurrence lines. @param string $start First DATE. @param bool $override Include one unchanged original identity, so the NC34 iterator branch runs. @return string Complete external calendar object. */
	public static function calendar(string $repetition, string $start = '20260101', bool $override = false): string {
		$end = (new \DateTimeImmutable($start))->modify('+1 day')->format('Ymd');
		return str_replace("\n", "\r\n", "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Native capacity proof//EN\n"
			. "BEGIN:VEVENT\nUID:capacity\nDTSTAMP:20260101T000000Z\nDTSTART;VALUE=DATE:$start\nDTEND;VALUE=DATE:$end\n$repetition\nEND:VEVENT\n"
			. ($override ? "BEGIN:VEVENT\nUID:capacity\nDTSTAMP:20260101T000000Z\nRECURRENCE-ID;VALUE=DATE:20260102\nDTSTART;VALUE=DATE:20260102\nDTEND;VALUE=DATE:20260103\nEND:VEVENT\n" : '')
			. "END:VCALENDAR\n");
	}
}
