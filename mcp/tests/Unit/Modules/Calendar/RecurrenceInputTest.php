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
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `recurrence` argument of calendar_create_event: every pattern #43 asks for becomes the RRULE RFC 5545 defines,
 * and each rule the input schema cannot express is refused by its argument path.
 */
final class RecurrenceInputTest extends TestCase {
	/** @return iterable<string, array{array<string, mixed>, bool, string}> argument, all-day flag and expected RRULE */
	public static function rules(): iterable {
		yield 'daily with count' => [['frequency' => 'DAILY', 'count' => 5], false, 'FREQ=DAILY;COUNT=5'];
		yield 'weekly on several days until an instant' => [['frequency' => 'WEEKLY', 'byDay' => ['tu', 'TH', 'FR'], 'until' => '2026-12-11T14:00:00-03:00'], false, 'FREQ=WEEKLY;UNTIL=20261211T170000Z;BYDAY=TU,TH,FR'];
		yield 'every two weeks' => [['frequency' => 'WEEKLY', 'interval' => 2, 'byDay' => ['TU'], 'count' => 4], false, 'FREQ=WEEKLY;INTERVAL=2;COUNT=4;BYDAY=TU'];
		yield 'first Tuesday' => [['frequency' => 'MONTHLY', 'byDay' => ['1TU'], 'count' => 4], false, 'FREQ=MONTHLY;COUNT=4;BYDAY=1TU'];
		yield 'fifth Tuesday from the end' => [['frequency' => 'MONTHLY', 'byDay' => ['-5TU']], false, 'FREQ=MONTHLY;BYDAY=-5TU'];
		yield 'every three months on the 1st' => [['frequency' => 'MONTHLY', 'interval' => 3, 'byMonthDay' => [1], 'count' => 4], false, 'FREQ=MONTHLY;INTERVAL=3;COUNT=4;BYMONTHDAY=1'];
		yield 'last day of the month counted from the end' => [['frequency' => 'MONTHLY', 'byMonthDay' => [-31]], false, 'FREQ=MONTHLY;BYMONTHDAY=-31'];
		yield 'daily on weekdays' => [['frequency' => 'DAILY', 'byDay' => ['MO', 'TU', 'WE', 'TH', 'FR']], false, 'FREQ=DAILY;BYDAY=MO,TU,WE,TH,FR'];
		yield 'yearly' => [['frequency' => 'YEARLY', 'byMonth' => [12], 'byMonthDay' => [1], 'count' => 3], false, 'FREQ=YEARLY;COUNT=3;BYMONTH=12;BYMONTHDAY=1'];
		yield 'yearly on the first Tuesday of December' => [['frequency' => 'YEARLY', 'byMonth' => [12], 'byDay' => ['1TU']], false, 'FREQ=YEARLY;BYMONTH=12;BYDAY=1TU'];
		yield 'daily on Tuesdays of December' => [['frequency' => 'DAILY', 'byDay' => ['TU'], 'byMonth' => [12]], false, 'FREQ=DAILY;BYMONTH=12;BYDAY=TU'];
		yield 'yearly in December, day taken from the start' => [['frequency' => 'YEARLY', 'byMonth' => [12]], false, 'FREQ=YEARLY;BYMONTH=12;BYMONTHDAY=1'];
		yield 'all-day until a day' => [['frequency' => 'WEEKLY', 'until' => '2026-12-22'], true, 'FREQ=WEEKLY;UNTIL=20261222'];
		yield 'interval 1 is the default' => [['frequency' => 'DAILY', 'interval' => 1], false, 'FREQ=DAILY'];
	}

	/**
	 * @param array<string, mixed> $recurrence argument
	 * @param bool $allDay whether the event is all-day
	 * @param string $expected RRULE value
	 * @return void the rule is written as RFC 5545 defines, UNTIL in the value type of DTSTART
	 */
	#[DataProvider('rules')]
	public function testPatternsBecomeTheirRrule(array $recurrence, bool $allDay, string $expected): void {
		$rule = (new RecurrenceInput(new DateInput()))->parse($recurrence, $this->timing($allDay));
		self::assertSame($expected, $rule->rrule($allDay));
		self::assertSame([], $rule->dates);
	}

	/**
	 * @return void extra and excluded dates are sorted instants, and a list of extra dates has no RRULE
	 */
	public function testDatesAreSortedAndReplaceTheRule(): void {
		$rule = (new RecurrenceInput(new DateInput()))->parse(['dates' => ['2026-12-17T12:00:00Z', '2026-12-10T09:00:00-03:00'], 'exceptDates' => ['2026-12-10T12:00:00Z']], $this->timing(false));
		self::assertNull($rule->rrule(false));
		self::assertTrue($rule->ends());
		self::assertSame(['2026-12-10T12:00:00+00:00', '2026-12-17T12:00:00+00:00'], array_map(static fn (DateTimeImmutable $d): string => $d->format(DATE_ATOM), $rule->dates));
		self::assertSame(['2026-12-10T12:00:00+00:00'], array_map(static fn (DateTimeImmutable $d): string => $d->format(DATE_ATOM), $rule->exceptDates));
		self::assertFalse((new RecurrenceInput(new DateInput()))->parse(['frequency' => 'DAILY'], $this->timing(false))->ends());
	}

	/** @return iterable<string, array{array<string, mixed>, bool, string}> argument, all-day flag and refused path */
	public static function refusals(): iterable {
		yield 'nothing repeats' => [[], false, 'recurrence'];
		yield 'rule and dates together' => [['frequency' => 'DAILY', 'dates' => ['2026-12-10T12:00:00Z']], false, 'recurrence.dates'];
		yield 'count and until together' => [['frequency' => 'DAILY', 'count' => 2, 'until' => '2026-12-10T12:00:00Z'], false, 'recurrence.until'];
		yield 'interval without frequency' => [['dates' => ['2026-12-10T12:00:00Z'], 'interval' => 2], false, 'recurrence.interval'];
		yield 'byDay without frequency' => [['dates' => ['2026-12-10T12:00:00Z'], 'byDay' => ['MO']], false, 'recurrence.byDay'];
		yield 'unknown weekday' => [['frequency' => 'WEEKLY', 'byDay' => ['XX']], false, 'recurrence.byDay'];
		yield 'position 0' => [['frequency' => 'MONTHLY', 'byDay' => ['0WE']], false, 'recurrence.byDay'];
		yield 'position beyond 53' => [['frequency' => 'YEARLY', 'byDay' => ['54MO']], false, 'recurrence.byDay'];
		yield 'position with WEEKLY' => [['frequency' => 'WEEKLY', 'byDay' => ['2WE']], false, 'recurrence.byDay'];
		yield 'repeated weekday' => [['frequency' => 'WEEKLY', 'byDay' => ['MO', 'mo']], false, 'recurrence.byDay'];
		yield 'day of month with WEEKLY' => [['frequency' => 'WEEKLY', 'byMonthDay' => [3]], false, 'recurrence.byMonthDay'];
		yield 'day of month 0' => [['frequency' => 'MONTHLY', 'byMonthDay' => [0]], false, 'recurrence.byMonthDay'];
		yield 'repeated month' => [['frequency' => 'YEARLY', 'byMonth' => [3, 3]], false, 'recurrence.byMonth'];
		yield 'until before start' => [['frequency' => 'DAILY', 'until' => '2026-11-30T12:00:00Z'], false, 'recurrence.until'];
		yield 'until with a time on an all-day event' => [['frequency' => 'DAILY', 'until' => '2026-12-10T12:00:00Z'], true, 'recurrence.until'];
		yield 'date not after start' => [['dates' => ['2026-12-01T12:00:00Z']], false, 'recurrence.dates'];
		yield 'repeated date' => [['dates' => ['2026-12-10T12:00:00Z', '2026-12-10T09:00:00-03:00']], false, 'recurrence.dates'];
		yield 'malformed excluded date' => [['frequency' => 'DAILY', 'exceptDates' => ['tomorrow']], false, 'recurrence.exceptDates'];
		yield 'yearly weekday without month (Sabre adds years only)' => [['frequency' => 'YEARLY', 'byDay' => ['1TU']], false, 'recurrence.byDay'];
		yield 'yearly day of month without month' => [['frequency' => 'YEARLY', 'byMonthDay' => [1]], false, 'recurrence.byMonthDay'];
		yield 'daily day of month (ignored by Sabre)' => [['frequency' => 'DAILY', 'byMonthDay' => [1]], false, 'recurrence.byMonthDay'];
		yield 'daily month (ignored by Sabre without byDay)' => [['frequency' => 'DAILY', 'byMonth' => [12]], false, 'recurrence.byMonth'];
		yield 'weekly month (ignored by Sabre)' => [['frequency' => 'WEEKLY', 'byMonth' => [12]], false, 'recurrence.byMonth'];
		yield 'monthly month (ignored by Sabre)' => [['frequency' => 'MONTHLY', 'byMonth' => [12]], false, 'recurrence.byMonth'];
		yield 'start not on the weekday' => [['frequency' => 'WEEKLY', 'byDay' => ['MO']], false, 'recurrence'];
		yield 'start not at the position' => [['frequency' => 'MONTHLY', 'byDay' => ['2TU']], false, 'recurrence'];
		yield 'start not on the day of month' => [['frequency' => 'MONTHLY', 'byMonthDay' => [15]], false, 'recurrence'];
		yield 'start not in the month' => [['frequency' => 'YEARLY', 'byMonth' => [11]], false, 'recurrence'];
	}

	/**
	 * @param array<string, mixed> $recurrence argument
	 * @param bool $allDay whether the event is all-day
	 * @param string $field expected argument path of the refusal
	 * @return void the refusal names the argument and no rule is produced
	 */
	#[DataProvider('refusals')]
	public function testInvalidRecurrenceIsRefused(array $recurrence, bool $allDay, string $field): void {
		try {
			(new RecurrenceInput(new DateInput()))->parse($recurrence, $this->timing($allDay));
			self::fail('Expected a refusal for ' . $field);
		} catch (CalendarArgumentException $refusal) {
			self::assertSame($field, $refusal->details()['field']);
		}
	}

	/**
	 * @param bool $allDay whether the event is all-day
	 * @return EventTiming the first occurrence, 2026-12-01 09:00 in São Paulo or the whole day
	 */
	private function timing(bool $allDay): EventTiming {
		$utc = new DateTimeZone('UTC');
		return $allDay
			? new EventTiming(new DateTimeImmutable('2026-12-01T00:00:00', $utc), new DateTimeImmutable('2026-12-02T00:00:00', $utc), true, null)
			: new EventTiming(new DateTimeImmutable('2026-12-01T12:00:00', $utc), new DateTimeImmutable('2026-12-01T13:00:00', $utc), false, new DateTimeZone('America/Sao_Paulo'));
	}
}
