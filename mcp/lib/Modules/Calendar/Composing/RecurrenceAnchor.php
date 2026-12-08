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
 * The start of a new series must itself be one of the occurrences its rule describes: RFC 5545 section 3.8.5.3 leaves a
 * set undefined when DTSTART is not synchronized with the rule, and Sabre then adds DTSTART as a stray occurrence
 * (WEEKLY;BYDAY=TU starting on a Monday yields that Monday too). This only checks membership of the start date in the
 * BYMONTH, BYMONTHDAY and BYDAY lists, in the zone of DTSTART; it never generates occurrences, which stay Sabre's.
 */
final class RecurrenceAnchor {
	/** Weekday codes by ISO-8601 day number. */
	private const DAYS = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];

	/**
	 * @param RecurrenceRule $rule validated repetition
	 * @param EventTiming $timing timing of the first occurrence
	 * @return void nothing when the start belongs to every list the rule has
	 * @throws CalendarArgumentException when the start is outside the rule
	 */
	public function assert(RecurrenceRule $rule, EventTiming $timing): void {
		if ($rule->frequency === null) {
			return;
		}
		$start = $timing->allDay ? $timing->start : $timing->start->setTimezone($timing->timeZone ?? new DateTimeZone('UTC'));
		$day = (int)$start->format('j');
		$length = (int)$start->format('t');
		$inMonth = $rule->byMonth === [] || in_array((int)$start->format('n'), $rule->byMonth, true);
		$inMonthDays = $rule->byMonthDay === [] || in_array($day, $rule->byMonthDay, true) || in_array($day - $length - 1, $rule->byMonthDay, true);
		$inDays = $rule->byDay === [] || $this->onDay($rule->byDay, $start, in_array($rule->frequency, ['MONTHLY', 'YEARLY'], true));
		if (!$inMonth || !$inMonthDays || !$inDays) {
			throw new CalendarArgumentException(RecurrenceMessages::startOffRule(), 'recurrence', RecurrenceMessages::startOffRule());
		}
	}

	/**
	 * @param list<string> $entries BYDAY entries, e.g. TU or 2WE
	 * @param DateTimeImmutable $start start date in its own zone
	 * @param bool $positions whether a position counts inside the month (MONTHLY, or YEARLY with BYMONTH)
	 * @return bool whether the start is on one of the entries
	 */
	private function onDay(array $entries, DateTimeImmutable $start, bool $positions): bool {
		$weekday = self::DAYS[(int)$start->format('N')];
		$day = (int)$start->format('j');
		$fromStart = intdiv($day - 1, 7) + 1;
		$fromEnd = -(intdiv((int)$start->format('t') - $day, 7) + 1);
		foreach ($entries as $entry) {
			$position = substr($entry, 0, -2);
			if (substr($entry, -2) !== $weekday) {
				continue;
			}
			if ($position === '' || ($positions && in_array((int)$position, [$fromStart, $fromEnd], true))) {
				return true;
			}
		}
		return false;
	}
}
