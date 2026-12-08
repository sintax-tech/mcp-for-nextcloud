<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;

/**
 * Turns the `recurrence` argument into a {@see RecurrenceRule}, with the rules the input schema cannot express:
 * RFC 5545 section 3.3.10 (a position on BYDAY only with MONTHLY or YEARLY, no BYMONTHDAY with WEEKLY, COUNT or
 * UNTIL), no repeated value, the native limit that a series is either an RRULE or extra dates, never both, only the
 * parts Sabre honors ({@see RecurrenceSupport}) and a start that belongs to the rule ({@see RecurrenceAnchor}).
 */
final class RecurrenceInput {
	/** Frequencies a new series may use. */
	public const FREQUENCIES = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];
	/** Largest COUNT: Sabre's default expansion ceiling (vobject 4.5.6 Settings::$maxRecurrences). */
	public const MAX_COUNT = 3500;
	/** Largest INTERVAL. */
	public const MAX_INTERVAL = 999;
	/** Most extra or excluded dates per list. */
	public const MAX_DATES = 100;
	/** A weekday, optionally led by a position from -53 to 53 other than 0 (RFC 5545 section 3.3.10). */
	private const DAY = '/^([+-]?(?:[1-9]|[1-4][0-9]|5[0-3]))?(MO|TU|WE|TH|FR|SA|SU)$/';

	/**
	 * @param DateInput $dates parsing of dates in the format of start
	 * @param RecurrenceSupport $support the rule parts Sabre honors per frequency
	 * @param RecurrenceAnchor $anchor the start belongs to the rule
	 */
	public function __construct(
		private DateInput $dates,
		private RecurrenceSupport $support = new RecurrenceSupport(),
		private RecurrenceAnchor $anchor = new RecurrenceAnchor(),
	) {
	}

	/**
	 * @param array<string, mixed> $recurrence the `recurrence` argument, already checked against its schema
	 * @param EventTiming $timing validated timing of the event the series starts with
	 * @return RecurrenceRule the validated repetition
	 * @throws CalendarArgumentException when the repetition breaks one of the rules above
	 */
	public function parse(array $recurrence, EventTiming $timing): RecurrenceRule {
		$frequency = isset($recurrence['frequency']) ? (string)$recurrence['frequency'] : null;
		$dates = $this->dateList($recurrence['dates'] ?? [], 'recurrence.dates', $timing);
		if ($frequency === null && $dates === []) {
			throw $this->invalid(RecurrenceMessages::nothingRepeats(), 'recurrence');
		}
		if ($frequency !== null && $dates !== []) {
			throw $this->invalid(RecurrenceMessages::ruleAndDates(), 'recurrence.dates');
		}
		if ($frequency === null) {
			foreach (['interval', 'count', 'until', 'byDay', 'byMonthDay', 'byMonth'] as $field) {
				if (array_key_exists($field, $recurrence)) {
					throw $this->invalid(RecurrenceMessages::needsFrequency($field), 'recurrence.' . $field);
				}
			}
		}
		if (isset($recurrence['count'], $recurrence['until'])) {
			throw $this->invalid(RecurrenceMessages::countAndUntil(), 'recurrence.until');
		}
		foreach ($dates as $date) {
			if ($date <= $timing->start) {
				throw $this->invalid(RecurrenceMessages::dateNotAfterStart(), 'recurrence.dates');
			}
		}
		$byDay = $this->days($recurrence['byDay'] ?? [], (string)$frequency);
		$byMonthDay = $this->monthDays($recurrence['byMonthDay'] ?? [], (string)$frequency);
		$byMonth = $this->unique(array_map('intval', $recurrence['byMonth'] ?? []), 'recurrence.byMonth');
		if ($frequency !== null) {
			$this->support->assert($frequency, $byDay, $byMonthDay, $byMonth);
		}
		if ($frequency === 'YEARLY' && $byMonth !== [] && $byDay === [] && $byMonthDay === []) {
			// RFC 5545 takes the day of the month from DTSTART and skips months without it; Sabre's nextYearly() sets that
			// day in every month and rolls over instead (31 January → 3 March). The same day written as BYMONTHDAY is the
			// same set under RFC 5545, and Sabre expands it correctly (RecurrenceExpansionTest).
			$byMonthDay = [(int)($timing->allDay ? $timing->start : $timing->start->setTimezone($timing->timeZone ?? new DateTimeZone('UTC')))->format('j')];
		}
		$rule = new RecurrenceRule(
			$frequency,
			(int)($recurrence['interval'] ?? 1),
			isset($recurrence['count']) ? (int)$recurrence['count'] : null,
			$this->until($recurrence['until'] ?? null, $timing),
			$byDay,
			$byMonthDay,
			$byMonth,
			$dates,
			$this->dateList($recurrence['exceptDates'] ?? [], 'recurrence.exceptDates', $timing),
		);
		$this->anchor->assert($rule, $timing);
		return $rule;
	}

	/**
	 * @param mixed $value the `until` argument, or null
	 * @param EventTiming $timing timing of the first occurrence
	 * @return DateTimeImmutable|null the inclusive last start, or null
	 * @throws CalendarArgumentException when it is not a date in the format of start or is before the start
	 */
	private function until(mixed $value, EventTiming $timing): ?DateTimeImmutable {
		if ($value === null) {
			return null;
		}
		$until = $this->date((string)$value, 'recurrence.until', $timing);
		if ($until < $timing->start) {
			throw $this->invalid(RecurrenceMessages::untilBeforeStart(), 'recurrence.until');
		}
		return $until;
	}

	/**
	 * @param array<int, mixed> $values weekday entries
	 * @param string $frequency the frequency of the series
	 * @return list<string> the entries, upper case
	 * @throws CalendarArgumentException on an invalid, repeated or misplaced entry
	 */
	private function days(array $values, string $frequency): array {
		$days = [];
		foreach ($values as $value) {
			$day = strtoupper((string)$value);
			if (preg_match(self::DAY, $day, $match) !== 1) {
				throw $this->invalid(RecurrenceMessages::invalidDay(), 'recurrence.byDay');
			}
			if ($match[1] !== '' && !in_array($frequency, ['MONTHLY', 'YEARLY'], true)) {
				throw $this->invalid(RecurrenceMessages::positionNeedsMonthOrYear(), 'recurrence.byDay');
			}
			$days[] = $day;
		}
		return $this->unique($days, 'recurrence.byDay');
	}

	/**
	 * @param array<int, mixed> $values days of the month
	 * @param string $frequency the frequency of the series
	 * @return list<int> the days
	 * @throws CalendarArgumentException on 0, a repeated day or WEEKLY
	 */
	private function monthDays(array $values, string $frequency): array {
		$days = array_map('intval', $values);
		if ($days !== [] && $frequency === 'WEEKLY') {
			throw $this->invalid(RecurrenceMessages::monthDayWithWeekly(), 'recurrence.byMonthDay');
		}
		if (in_array(0, $days, true)) {
			throw $this->invalid(RecurrenceMessages::invalidMonthDay(), 'recurrence.byMonthDay');
		}
		return $this->unique($days, 'recurrence.byMonthDay');
	}

	/**
	 * @param array<int, mixed> $values dates in the format of start
	 * @param string $field argument path used in errors
	 * @param EventTiming $timing timing of the first occurrence
	 * @return list<DateTimeImmutable> the dates, sorted, each once
	 * @throws CalendarArgumentException on an invalid or repeated date
	 */
	private function dateList(array $values, string $field, EventTiming $timing): array {
		$dates = array_map(fn (mixed $value): DateTimeImmutable => $this->date((string)$value, $field, $timing), array_values($values));
		$stamps = array_map(static fn (DateTimeImmutable $date): int => $date->getTimestamp(), $dates);
		if (count(array_unique($stamps)) !== count($stamps)) {
			throw $this->invalid(RecurrenceMessages::repeated(), $field);
		}
		usort($dates, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);
		return $dates;
	}

	/**
	 * @param string $value date in the format of start
	 * @param string $field argument path used in errors
	 * @param EventTiming $timing timing of the first occurrence
	 * @return DateTimeImmutable instant in UTC, or civil day at UTC midnight for an all-day event
	 * @throws CalendarArgumentException when the value has the wrong format
	 */
	private function date(string $value, string $field, EventTiming $timing): DateTimeImmutable {
		return $timing->allDay ? $this->dates->day($value, $field) : $this->dates->parse($value, $field);
	}

	/**
	 * @template T of int|string
	 * @param list<T> $values values of one list
	 * @param string $field argument path used in errors
	 * @return list<T> the same values
	 * @throws CalendarArgumentException when a value repeats
	 */
	private function unique(array $values, string $field): array {
		if (count(array_unique($values)) !== count($values)) {
			throw $this->invalid(RecurrenceMessages::repeated(), $field);
		}
		return $values;
	}

	/**
	 * @param string $message translated reason
	 * @param string $field argument path
	 * @return CalendarArgumentException the refusal, answered with JSON-RPC -32602
	 */
	private function invalid(string $message, string $field): CalendarArgumentException {
		return new CalendarArgumentException($message, $field, $message);
	}
}
