<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every repetition calendar_create_event accepts, written as it would be and expanded by the Sabre the server ships:
 * the occurrences are the ones RFC 5545 describes (checked by hand), so no accepted rule can be stored and then read
 * differently. The combinations Sabre ignores, which the review reproduced, are refused before anything is written.
 * The series starts on Tuesday 2026-12-01 at 09:00 in São Paulo (12:00 UTC, no daylight saving there).
 */
final class RecurrenceExpansionTest extends TestCase {
	/** @return iterable<string, array{array<string, mixed>, list<string>}> argument and expected UTC starts */
	public static function accepted(): iterable {
		yield 'weekly on Tuesday, Thursday and Friday' => [['frequency' => 'WEEKLY', 'byDay' => ['TU', 'TH', 'FR'], 'count' => 5],
			['2026-12-01', '2026-12-03', '2026-12-04', '2026-12-08', '2026-12-10']];
		yield 'every two weeks on Tuesday and Thursday' => [['frequency' => 'WEEKLY', 'interval' => 2, 'byDay' => ['TU', 'TH'], 'count' => 4],
			['2026-12-01', '2026-12-03', '2026-12-15', '2026-12-17']];
		yield 'daily on weekdays' => [['frequency' => 'DAILY', 'byDay' => ['MO', 'TU', 'WE', 'TH', 'FR'], 'count' => 5],
			['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07']];
		yield 'first Tuesday of each month' => [['frequency' => 'MONTHLY', 'byDay' => ['1TU'], 'count' => 3],
			['2026-12-01', '2027-01-05', '2027-02-02']];
		yield 'fifth Tuesday from the end, only in months that have one' => [['frequency' => 'MONTHLY', 'byDay' => ['-5TU'], 'count' => 2],
			['2026-12-01', '2027-03-02']];
		yield 'day 31 from the end, only in months of 31 days' => [['frequency' => 'MONTHLY', 'byMonthDay' => [-31], 'count' => 3],
			['2026-12-01', '2027-01-01', '2027-03-01']];
		yield 'every three months on the 1st' => [['frequency' => 'MONTHLY', 'interval' => 3, 'byMonthDay' => [1], 'count' => 3],
			['2026-12-01', '2027-03-01', '2027-06-01']];
		yield 'first Tuesday of December every year' => [['frequency' => 'YEARLY', 'byMonth' => [12], 'byDay' => ['1TU'], 'count' => 3],
			['2026-12-01', '2027-12-07', '2028-12-05']];
		yield 'December 1st every year' => [['frequency' => 'YEARLY', 'byMonth' => [12], 'byMonthDay' => [1], 'count' => 2],
			['2026-12-01', '2027-12-01']];
	}

	/**
	 * @param array<string, mixed> $recurrence argument
	 * @param list<string> $days expected days of the occurrences, each at 12:00 UTC
	 * @return void Sabre expands the written series to exactly those occurrences
	 */
	#[DataProvider('accepted')]
	public function testAcceptedRuleExpandsAsRfc5545Describes(array $recurrence, array $days): void {
		$timing = new EventTiming(new DateTimeImmutable('2026-12-01T12:00:00Z'), new DateTimeImmutable('2026-12-01T13:00:00Z'), false, new DateTimeZone('America/Sao_Paulo'));
		$rule = (new RecurrenceInput(new DateInput()))->parse($recurrence, $timing);
		$calendar = (new EventBuilder())->create('rc-expansion', ['summary' => 'Series'], $timing, new DateTimeImmutable('2026-11-17T12:00:00Z'));
		(new RecurrenceWriter())->apply($calendar->VEVENT, $rule, $timing);
		$starts = (new SeriesSample())->first($calendar, 'rc-expansion')['starts'];
		self::assertSame(array_map(static fn (string $day): string => $day . 'T12:00:00+00:00', $days), array_map(static fn (DateTimeImmutable $start): string => $start->format(DATE_ATOM), $starts));
	}

	/** @return iterable<string, array{string, array<string, mixed>, string, list<string>}> start, argument, RRULE written and expected days */
	public static function monthEnds(): iterable {
		yield 'yearly in January and February from the 31st' => ['2026-01-31', ['frequency' => 'YEARLY', 'byMonth' => [1, 2], 'count' => 4],
			'FREQ=YEARLY;COUNT=4;BYMONTH=1,2;BYMONTHDAY=31', ['2026-01-31', '2027-01-31', '2028-01-31', '2029-01-31']];
		yield 'yearly in January and March from the 31st' => ['2026-01-31', ['frequency' => 'YEARLY', 'byMonth' => [1, 3], 'count' => 4],
			'FREQ=YEARLY;COUNT=4;BYMONTH=1,3;BYMONTHDAY=31', ['2026-01-31', '2026-03-31', '2027-01-31', '2027-03-31']];
		yield 'yearly in January, February and April from the 30th' => ['2026-01-30', ['frequency' => 'YEARLY', 'byMonth' => [1, 2, 4], 'count' => 5],
			'FREQ=YEARLY;COUNT=5;BYMONTH=1,2,4;BYMONTHDAY=30', ['2026-01-30', '2026-04-30', '2027-01-30', '2027-04-30', '2028-01-30']];
		yield 'yearly in February from the 29th, leap years only' => ['2028-02-29', ['frequency' => 'YEARLY', 'byMonth' => [2], 'count' => 3],
			'FREQ=YEARLY;COUNT=3;BYMONTH=2;BYMONTHDAY=29', ['2028-02-29', '2032-02-29', '2036-02-29']];
		yield 'daily on Mondays of January across the year' => ['2026-01-12', ['frequency' => 'DAILY', 'byDay' => ['MO'], 'byMonth' => [1], 'count' => 5],
			'FREQ=DAILY;COUNT=5;BYMONTH=1;BYDAY=MO', ['2026-01-12', '2026-01-19', '2026-01-26', '2027-01-04', '2027-01-11']];
		yield 'daily on Mondays and Thursdays of December and January' => ['2026-12-28', ['frequency' => 'DAILY', 'byDay' => ['MO', 'TH'], 'byMonth' => [12, 1], 'count' => 6],
			'FREQ=DAILY;COUNT=6;BYMONTH=12,1;BYDAY=MO,TH', ['2026-12-28', '2026-12-31', '2027-01-04', '2027-01-07', '2027-01-11', '2027-01-14']];
	}

	/**
	 * @param string $day first occurrence, at 09:00 UTC
	 * @param array<string, mixed> $recurrence argument
	 * @param string $rrule RRULE the series is written with
	 * @param list<string> $days expected days, each at 09:00 UTC
	 * @return void a yearly rule by month alone is written with the start day as BYMONTHDAY, so Sabre skips the months
	 *              without that day as RFC 5545 says instead of rolling over; daily days limited to months cross the year
	 */
	#[DataProvider('monthEnds')]
	public function testMonthEndsAndMonthLimitsExpandAsRfc5545Describes(string $day, array $recurrence, string $rrule, array $days): void {
		$start = new DateTimeImmutable($day . 'T09:00:00Z');
		$timing = new EventTiming($start, $start->modify('+1 hour'), false, null);
		$rule = (new RecurrenceInput(new DateInput()))->parse($recurrence, $timing);
		self::assertSame($rrule, $rule->rrule(false));
		$calendar = (new EventBuilder())->create('rc-month-end', ['summary' => 'Series'], $timing, $start);
		(new RecurrenceWriter())->apply($calendar->VEVENT, $rule, $timing);
		$starts = (new SeriesSample())->first($calendar, 'rc-month-end')['starts'];
		self::assertSame(array_map(static fn (string $d): string => $d . 'T09:00:00+00:00', $days), array_map(static fn (DateTimeImmutable $s): string => $s->format(DATE_ATOM), $starts));
	}

	/** @return iterable<string, array{string, array<string, mixed>}> start and a rule Sabre would not honor */
	public static function ignored(): iterable {
		yield 'yearly second Wednesday without month (Sabre repeats 14 January)' => ['2026-01-14T12:00:00Z', ['frequency' => 'YEARLY', 'byDay' => ['2WE'], 'count' => 3]];
		yield 'daily on the 15th (Sabre repeats every day)' => ['2026-01-15T12:00:00Z', ['frequency' => 'DAILY', 'byMonthDay' => [15]]];
		yield 'daily in December without weekdays (Sabre repeats every day)' => ['2026-12-01T12:00:00Z', ['frequency' => 'DAILY', 'byMonth' => [12]]];
		yield 'monthly in December (Sabre repeats every month)' => ['2026-12-15T12:00:00Z', ['frequency' => 'MONTHLY', 'byMonth' => [12]]];
		yield 'weekly on Tuesday from a Monday (Sabre adds the Monday)' => ['2026-01-05T12:00:00Z', ['frequency' => 'WEEKLY', 'byDay' => ['TU'], 'count' => 3]];
	}

	/**
	 * @param string $start first occurrence in UTC
	 * @param array<string, mixed> $recurrence argument
	 * @return void the rule is refused, so it is never written
	 */
	#[DataProvider('ignored')]
	public function testRuleSabreWouldNotHonorIsRefused(string $start, array $recurrence): void {
		$begin = new DateTimeImmutable($start);
		$this->expectException(CalendarArgumentException::class);
		(new RecurrenceInput(new DateInput()))->parse($recurrence, new EventTiming($begin, $begin->modify('+1 hour'), false, null));
	}
}
