<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\{DateTime as DateProperty, Period};
use Throwable;
use UnexpectedValueException;

/** Exact read-only PERIOD projection for Sabre's date-only RDateIterator; native stored properties stay untouched. */
final class PeriodProjection {
	/** Stateless projection only. */
	private function __construct() {}

	/**
	 * @param VCalendar $source Native stored object, never mutated or written by this adapter.
	 * @param string $uid Series selected for native iteration.
	 * @param DateTimeZone $timezone Native floating timezone supplied to the same iterator.
	 * @return VCalendar A clone whose PERIOD starts are dates and whose non-excluded periods have exact-end overrides.
	 * @throws CalendarException Generic refusal without a parser chain when no exact projection exists.
	 */
	public static function forIteration(VCalendar $source, string $uid, DateTimeZone $timezone): VCalendar {
		$copy = clone $source;
		try {
			$masters = [];
			foreach ($copy->select('VEVENT') as $event) {
				if ((string)$event->UID === $uid && !isset($event->{'RECURRENCE-ID'})) { $masters[] = $event; }
			}
			$master = $masters[0] ?? null;
			if (!$master instanceof VEvent) { return $copy; }
			$periods = array_values(array_filter($master->select('RDATE'), static fn ($property): bool => $property instanceof Period));
			if ($periods === []) { return $copy; }
			if (count($masters) !== 1) { throw new UnexpectedValueException(); }
			$overrides = [];
			foreach ($copy->select('VEVENT') as $event) {
				if ((string)$event->UID !== $uid || !isset($event->{'RECURRENCE-ID'})) { continue; }
				$property = $event->{'RECURRENCE-ID'};
				if (!$property instanceof DateProperty) { throw new UnexpectedValueException(); }
				$overrides[InstanceKey::instant($property->getDateTime($timezone), $property->hasTime())] = true;
			}
			if (!$master->DTSTART instanceof DateProperty || !$master->DTSTART->hasTime()) { throw new UnexpectedValueException(); }
			foreach ($periods as $property) {
				foreach ($property->getParts() as $part) {
					$start = explode('/', (string)$part, 2)[0];
					if (!isset($property['TZID']) && !str_ends_with($start, 'Z')) { throw new UnexpectedValueException(); }
				}
			}
			$dates = new ExplicitDates(); $ends = $dates->periodEnds($master);
			(new PeriodAtStart($dates))->assertSameOccurrence($master);
			$excluded = [];
			foreach ($master->select('EXDATE') as $property) {
				if (!$property instanceof DateProperty) { throw new UnexpectedValueException(); }
				foreach ($property->getDateTimes($timezone) as $date) { $excluded[InstanceKey::instant($date, $property->hasTime())] = true; }
			}
			foreach ($periods as $property) { $master->remove($property); }
			$starts = [];
			foreach ($ends as $key => $end) {
				$start = IntendedRange::start($key);
				if ($end <= $start) { throw new UnexpectedValueException(); }
				$stamp = gmdate('Ymd\THis\Z', $start); $starts[] = $stamp;
				if (isset($excluded[$key]) || isset($overrides[$key])) { continue; }
				$event = clone $master;
				unset($event->RRULE, $event->RDATE, $event->EXDATE, $event->DURATION, $event->DTSTART, $event->DTEND);
				$event->add('RECURRENCE-ID', $stamp);
				$event->add('DTSTART', $stamp);
				$event->add('DTEND', gmdate('Ymd\THis\Z', $end));
				$copy->add($event);
			}
			if ($starts !== []) { $master->add('RDATE', $starts); }
			return $copy;
		} catch (Throwable) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
	}
}
