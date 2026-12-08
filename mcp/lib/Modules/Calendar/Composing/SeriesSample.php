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
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Sabre\VObject\Recur\NoInstancesException;

/**
 * Reads a new series through Sabre's EventIterator, the expansion the server itself uses, before anything is written:
 * the series must have an occurrence (the server answers 403 to one without), each excluded date must be the start of
 * an occurrence, and the plan shows only the first occurrences. Sabre's own ceiling (Settings::$maxRecurrences) bounds
 * every walk; reaching it is a limit refusal, never an endless expansion.
 */
final class SeriesSample {
	/** Occurrences the plan lists. */
	public const SAMPLES = 10;

	/**
	 * @param VCalendar $vcalendar the new series, RRULE or RDATE and EXDATE already written
	 * @param string $uid UID of the series
	 * @param RecurrenceRule $rule the repetition written on it
	 * @return void nothing when the series is valid
	 * @throws CalendarArgumentException when an excluded date misses every occurrence or nothing is left
	 * @throws CalendarException when checking would exceed Sabre's expansion ceiling
	 */
	public function verify(VCalendar $vcalendar, string $uid, RecurrenceRule $rule): void {
		if ($rule->exceptDates !== []) {
			$plain = clone $vcalendar;
			unset($plain->VEVENT->EXDATE);
			$stamps = array_map(static fn (DateTimeImmutable $date): int => $date->getTimestamp(), $rule->exceptDates);
			if ($this->missing($plain, $uid, $stamps, $rule->count !== null) !== []) {
				throw new CalendarArgumentException(RecurrenceMessages::exceptDateMissed(), 'recurrence.exceptDates', RecurrenceMessages::exceptDateMissed());
			}
		}
		if ($this->walk($vcalendar, $uid, 1, null, false) === []) {
			throw new CalendarArgumentException(RecurrenceMessages::noOccurrence(), 'recurrence', RecurrenceMessages::noOccurrence());
		}
	}

	/**
	 * @param VCalendar $plain the series without EXDATE and without overrides
	 * @param string $uid UID of the series
	 * @param list<int> $timestamps instants that must be occurrences of it
	 * @param bool $boundedByCount whether COUNT ends the series within Sabre's ceiling
	 * @return list<int> the instants that are no occurrence of the series, in the given order
	 * @throws CalendarException when checking would exceed Sabre's expansion ceiling of a series that may go on
	 */
	public function missing(VCalendar $plain, string $uid, array $timestamps, bool $boundedByCount): array {
		if ($timestamps === []) {
			return [];
		}
		$starts = array_map(static fn (DateTimeImmutable $start): int => $start->getTimestamp(), $this->walk($plain, $uid, null, max($timestamps), $boundedByCount));
		return array_values(array_filter($timestamps, static fn (int $timestamp): bool => !in_array($timestamp, $starts, true)));
	}

	/**
	 * @param VCalendar $vcalendar the series
	 * @param string $uid UID of the series
	 * @return array{starts: list<DateTimeImmutable>, more: bool} the first starts in UTC and whether more follow
	 * @throws CalendarException when listing would exceed Sabre's expansion ceiling
	 */
	public function first(VCalendar $vcalendar, string $uid): array {
		$starts = $this->walk($vcalendar, $uid, self::SAMPLES + 1, null, false);
		return ['starts' => array_slice($starts, 0, self::SAMPLES), 'more' => count($starts) > self::SAMPLES];
	}

	/**
	 * The first occurrences as Sabre expands them, excluded ones left out: each a VEVENT with its own DTSTART and DTEND
	 * in the zone of the series, the duration of the series and no recurrence property, so it can be checked like a
	 * single event.
	 *
	 * @param VCalendar $vcalendar the series
	 * @param string $uid UID of the series
	 * @return array{events: list<VEvent>, ids: list<int>, more: bool} up to SAMPLES occurrences, the original instant
	 *         (RECURRENCE-ID) of each, and whether more follow
	 * @throws CalendarException when listing would exceed Sabre's expansion ceiling
	 */
	public function firstEvents(VCalendar $vcalendar, string $uid): array {
		$found = $this->events($vcalendar, $uid, self::SAMPLES + 1, null);
		$more = count($found) > self::SAMPLES;
		$found = array_slice($found, 0, self::SAMPLES, true);
		return ['events' => array_values($found), 'ids' => array_keys($found), 'more' => $more];
	}

	/**
	 * @param VCalendar $vcalendar the series as stored
	 * @param string $uid UID of the series
	 * @param list<int> $ids original instants (RECURRENCE-ID) wanted
	 * @return array<int, VEvent> the occurrence of each wanted instant that the series has, by that instant, prepared
	 *         like {@see firstEvents()}
	 * @throws CalendarException when listing would exceed Sabre's expansion ceiling
	 */
	public function eventsAt(VCalendar $vcalendar, string $uid, array $ids): array {
		if ($ids === []) {
			return [];
		}
		return array_intersect_key($this->events($vcalendar, $uid, null, max($ids)), array_flip($ids));
	}

	/**
	 * @param VCalendar $vcalendar calendar holding the series
	 * @param string $uid UID of the series
	 * @param int|null $limit most occurrences, or null for no count limit
	 * @param int|null $until last original instant to reach, inclusive, or null
	 * @return array<int, VEvent> occurrences by original instant, without RECURRENCE-ID, RRULE, RDATE and EXDATE
	 * @throws CalendarException when listing would exceed Sabre's expansion ceiling
	 */
	private function events(VCalendar $vcalendar, string $uid, ?int $limit, ?int $until): array {
		try {
			$iterator = new EventIterator(PeriodProjection::forIteration($vcalendar, $uid, new DateTimeZone('UTC')), $uid, new DateTimeZone('UTC'));
		} catch (NoInstancesException) {
			return [];
		}
		$events = [];
		try {
			while ($iterator->valid() && ($limit === null || count($events) < $limit)) {
				$event = $iterator->getEventObject();
				$id = isset($event->{'RECURRENCE-ID'}) ? $event->{'RECURRENCE-ID'}->getDateTime(new DateTimeZone('UTC'))->getTimestamp() : $iterator->getDtStart()->getTimestamp();
				if ($until !== null && $id > $until) {
					break;
				}
				unset($event->{'RECURRENCE-ID'}, $event->RRULE, $event->RDATE, $event->EXDATE);
				$events[$id] = $event;
				if (($limit !== null && count($events) >= $limit) || $id === $until) {
					break;
				}
				$iterator->next();
			}
		} catch (MaxInstancesExceededException) {
			throw CalendarException::limit(CalendarMessages::expansionLimit());
		}
		return $events;
	}

	/**
	 * Walks the occurrences and stops as soon as the target is reached, before asking Sabre for one more: its valid()
	 * throws once the counter passes Settings::$maxRecurrences, even after the last occurrence of a finished series.
	 *
	 * @param VCalendar $vcalendar calendar holding the series
	 * @param string $uid UID of the series
	 * @param int|null $limit most starts to return, or null for no count limit
	 * @param int|null $until last timestamp to reach, inclusive, or null for no time limit
	 * @param bool $boundedByCount whether COUNT, at most {@see RecurrenceInput::MAX_COUNT}, ends the series within
	 *                             Sabre's ceiling, so reaching the ceiling means the series is over
	 * @return list<DateTimeImmutable> occurrence starts in UTC, in order
	 * @throws CalendarException when the walk reaches Sabre's expansion ceiling of a series that may go on
	 */
	private function walk(VCalendar $vcalendar, string $uid, ?int $limit, ?int $until, bool $boundedByCount): array {
		try {
			$iterator = new EventIterator(PeriodProjection::forIteration($vcalendar, $uid, new DateTimeZone('UTC')), $uid, new DateTimeZone('UTC'));
		} catch (NoInstancesException) {
			return [];
		}
		$starts = [];
		try {
			while ($iterator->valid()) {
				$start = DateTimeImmutable::createFromInterface($iterator->getDtStart())->setTimezone(new DateTimeZone('UTC'));
				if ($until !== null && $start->getTimestamp() > $until) {
					break;
				}
				$starts[] = $start;
				if (($limit !== null && count($starts) >= $limit) || ($until !== null && $start->getTimestamp() === $until)) {
					break;
				}
				$iterator->next();
			}
		} catch (MaxInstancesExceededException) {
			if (!$boundedByCount) {
				throw CalendarException::limit(CalendarMessages::expansionLimit());
			}
		}
		return $starts;
	}
}
