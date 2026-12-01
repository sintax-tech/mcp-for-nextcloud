<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Sabre\VObject\Recur\NoInstancesException;
use Sabre\VObject\Settings;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;

/**
 * Expands the events of one calendar object into the occurrences overlapping a window.
 *
 * RRULE, RDATE, EXDATE and RECURRENCE-ID overrides are handled by Sabre's EventIterator;
 * cancelled overrides are dropped. All-day events keep civil days; floating times use the supplied native zone (UTC by default).
 */
final class EventExpander {
	/** Most occurrences one series may produce inside the window. */
	public const MAX_OCCURRENCES_PER_SERIES = 500;
	/** Most iterator steps per series, counting the ones skipped before the window. */
	public const MAX_ITERATIONS_PER_SERIES = 100000;

	/**
	 * @param VCalendar $vcalendar parsed calendar object
	 * @param DateTimeImmutable $from inclusive window start
	 * @param DateTimeImmutable $to exclusive window end
	 * @param DateTimeZone|null $timezone native calendar timezone for floating values; existing callers default to UTC
	 * @param Closure(VEvent):bool|null $include Optional generic admission before accumulation/limit; no policy/store is owned here.
	 * @return list<array{event: VEvent, start: DateTimeImmutable, end: DateTimeImmutable}> the occurrences overlapping the window, cancelled overrides left out
	 * @throws CalendarException when a series exceeds the occurrence or iteration limit
	 */
	public function occurrences(VCalendar $vcalendar, DateTimeImmutable $from, DateTimeImmutable $to, ?DateTimeZone $timezone = null, ?Closure $include = null): array {
		$uids = [];
		foreach ($vcalendar->select('VEVENT') as $event) {
			if (isset($event->UID)) {
				$uids[(string)$event->UID] = true;
			}
		}
		$out = [];
		// Our own limits replace Sabre's global cap, which also counts occurrences before the window.
		$previous = Settings::$maxRecurrences;
		Settings::$maxRecurrences = -1;
		try {
			foreach (array_keys($uids) as $uid) {
				array_push($out, ...$this->series($vcalendar, (string)$uid, $from, $to, $timezone ?? new DateTimeZone('UTC'), $include));
			}
		} finally {
			Settings::$maxRecurrences = $previous;
		}
		return $out;
	}

	/**
	 * @param VCalendar $vcalendar parsed calendar object
	 * @param string $uid series UID
	 * @param DateTimeImmutable $from inclusive window start
	 * @param DateTimeImmutable $to exclusive window end
	 * @param DateTimeZone $timezone native calendar timezone used by the Sabre iterator
	 * @param Closure(VEvent):bool|null $include Optional operation-local admission; failure propagates.
	 * @return list<array{event: VEvent, start: DateTimeImmutable, end: DateTimeImmutable}> the occurrences of one series overlapping the window
	 * @throws CalendarException when the series exceeds a limit
	 */
	private function series(VCalendar $vcalendar, string $uid, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $timezone, ?Closure $include): array {
		try {
			$iterator = new EventIterator($vcalendar, $uid, $timezone);
		} catch (NoInstancesException) {
			return [];
		}
		$out = [];
		$steps = 0;
		try {
			while ($iterator->valid()) {
				if (++$steps > self::MAX_ITERATIONS_PER_SERIES) {
					throw CalendarException::limit(CalendarMessages::expansionLimit());
				}
				$start = DateTimeImmutable::createFromInterface($iterator->getDtStart());
				if ($start >= $to) {
					break;
				}
				$end = DateTimeImmutable::createFromInterface($iterator->getDtEnd());
				$event = $iterator->getEventObject();
				if ($end > $from && !$this->cancelledOverride($event) && $this->included($event, $include)) {
					if (count($out) >= self::MAX_OCCURRENCES_PER_SERIES) {
						throw CalendarException::limit(CalendarMessages::occurrenceLimit());
					}
					$out[] = ['event' => $event, 'start' => $start, 'end' => $end];
				}
				$iterator->next();
			}
		} catch (MaxInstancesExceededException) {
			throw CalendarException::limit(CalendarMessages::expansionLimit());
		}
		return $out;
	}

	/** @param VEvent $event Native generated/override component. @param Closure(VEvent):bool|null $include Generic admission.
	 * @return bool Explicit decision; null or another wrong type must never silently become false.
	 * @throws UnexpectedValueException Invalid predicate result. Other predicate failures propagate unchanged.
	 */
	private function included(VEvent $event, ?Closure $include): bool {
		if ($include === null) { return true; }
		$result = $include($event);
		if (!is_bool($result)) { throw new UnexpectedValueException('Invalid occurrence predicate'); }
		return $result;
	}

	/**
	 * @param VEvent $event occurrence object returned by the iterator
	 * @return bool whether it is an override marked STATUS:CANCELLED
	 */
	private function cancelledOverride(VEvent $event): bool {
		return isset($event->{'RECURRENCE-ID'}) && strtoupper((string)($event->STATUS ?? '')) === 'CANCELLED';
	}
}
