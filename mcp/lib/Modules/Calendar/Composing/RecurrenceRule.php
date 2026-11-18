<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A validated repetition of a new event: either an RRULE (frequency with its parts) or a list of extra dates, never
 * both, because Sabre's EventIterator lets RDATE replace RRULE (vobject 4.5.6, EventIterator.php:170-179). Dates are
 * instants in UTC, or civil days at UTC midnight for an all-day event, like {@see EventTiming}.
 */
final class RecurrenceRule {
	/**
	 * @param string|null $frequency DAILY, WEEKLY, MONTHLY or YEARLY; null for a list of extra dates
	 * @param int $interval period multiplier, 1 or more
	 * @param int|null $count total number of occurrences, or null
	 * @param DateTimeImmutable|null $until inclusive last start, or null
	 * @param list<string> $byDay weekday entries, upper case, e.g. MO or 2WE
	 * @param list<int> $byMonthDay days of the month
	 * @param list<int> $byMonth months
	 * @param list<DateTimeImmutable> $dates extra occurrences (RDATE), sorted
	 * @param list<DateTimeImmutable> $exceptDates excluded occurrences (EXDATE), sorted
	 */
	public function __construct(
		public readonly ?string $frequency,
		public readonly int $interval,
		public readonly ?int $count,
		public readonly ?DateTimeImmutable $until,
		public readonly array $byDay,
		public readonly array $byMonthDay,
		public readonly array $byMonth,
		public readonly array $dates,
		public readonly array $exceptDates,
	) {
	}

	/**
	 * The RRULE value, with UNTIL in the value type of DTSTART (RFC 5545 section 3.3.10): a DATE for an all-day event,
	 * else a UTC DATE-TIME.
	 *
	 * @param bool $allDay whether the event is all-day
	 * @return string|null the RRULE value, or null for a list of extra dates
	 */
	public function rrule(bool $allDay): ?string {
		if ($this->frequency === null) {
			return null;
		}
		$parts = ['FREQ=' . $this->frequency];
		if ($this->interval > 1) {
			$parts[] = 'INTERVAL=' . $this->interval;
		}
		if ($this->count !== null) {
			$parts[] = 'COUNT=' . $this->count;
		}
		if ($this->until !== null) {
			$until = $this->until->setTimezone(new DateTimeZone('UTC'));
			$parts[] = 'UNTIL=' . $until->format($allDay ? 'Ymd' : 'Ymd\THis\Z');
		}
		foreach (['BYMONTH' => $this->byMonth, 'BYMONTHDAY' => $this->byMonthDay, 'BYDAY' => $this->byDay] as $name => $values) {
			if ($values !== []) {
				$parts[] = $name . '=' . implode(',', $values);
			}
		}
		return implode(';', $parts);
	}

	/**
	 * @return bool whether the series has a last occurrence
	 */
	public function ends(): bool {
		return $this->frequency === null || $this->count !== null || $this->until !== null;
	}
}
