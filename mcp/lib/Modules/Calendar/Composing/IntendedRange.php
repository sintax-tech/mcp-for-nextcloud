<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * The time a series really occupies, read independently of any server indexer: every live nominal occurrence (DTSTART,
 * RRULE slots, RDATE values, minus EXDATE) with the master's duration, a PERIOD with its own, and every override that is
 * not cancelled at its own moved times. Like the native index, an endless rule and anything later stop at its ceiling.
 */
final class IntendedRange {
	/** The native index ceiling (CalDavBackend::MAX_DATE in both pins). */
	public const MAX_DATE = '2038-01-01';

	/** @param NominalSet $nominal RRULE slots. @param ExplicitDates $dates RDATE and EXDATE values. */
	public function __construct(private NominalSet $nominal = new NominalSet(), private ExplicitDates $dates = new ExplicitDates()) {}

	/**
	 * @param VCalendar $calendar One series.
	 * @return array{first:int, last:int}|null Start of its first and end of its last live occurrence, or null without any.
	 * @throws CalendarException When it has no single master or its repetition cannot be read.
	 */
	public function of(VCalendar $calendar): ?array {
		$master = null;
		$overrides = [];
		foreach ($calendar->select('VEVENT') as $event) {
			if (!isset($event->{'RECURRENCE-ID'})) {
				if ($master !== null) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
				$master = $event;
				continue;
			}
			$rid = $event->{'RECURRENCE-ID'};
			if (!$rid instanceof DateProperty) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
			$overrides[InstanceKey::of($rid)] = $event;
		}
		if (!$master instanceof VEvent || !$master->DTSTART instanceof DateProperty) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		$ceiling = (new DateTimeImmutable(self::MAX_DATE, new DateTimeZone('UTC')))->getTimestamp();
		$length = $this->length($master);
		$parts = isset($master->RRULE) ? array_change_key_case($master->RRULE->getParts(), CASE_UPPER) : [];
		$endless = isset($master->RRULE) && !isset($parts['COUNT']) && !isset($parts['UNTIL']);
		$limit = $master->DTSTART->hasTime() ? 'T' . $ceiling : 'D' . self::MAX_DATE;
		$keys = [InstanceKey::of($master->DTSTART), ...$this->dates->keys($master, 'RDATE'), ...($endless ? [] : $this->nominal->ruleSlotsUntil($master, $limit))];
		$periods = $this->dates->periodEnds($master);
		$excluded = $this->nominal->excluded($master);
		$spans = [];
		foreach (array_unique($keys) as $key) {
			if (isset($overrides[$key]) || in_array($key, $excluded, true)) { continue; }
			$start = self::start($key);
			$spans[] = [$start, $periods[$key] ?? $start + $length];
		}
		foreach ($overrides as $event) {
			if (strtoupper(trim((string)$event->STATUS)) === 'CANCELLED' || !$event->DTSTART instanceof DateProperty) { continue; }
			$start = $event->DTSTART->getDateTime(new DateTimeZone('UTC'))->getTimestamp();
			$spans[] = [$start, $start + $this->length($event)];
		}
		if ($spans === []) { return null; }
		$last = $endless ? $ceiling : max(array_column($spans, 1));
		return ['first' => min(array_column($spans, 0)), 'last' => min($last, $ceiling)];
	}

	/** @param string $key Instance key. @return int Its start; a civil day starts at UTC midnight, as the server reads a DATE. */
	private static function start(string $key): int {
		return $key[0] === 'T' ? (int)substr($key, 1) : (new DateTimeImmutable(substr($key, 1), new DateTimeZone('UTC')))->getTimestamp();
	}

	/** @param VEvent $event Master or override. @return int Its duration in seconds: DTEND, DURATION, one day for a DATE, else none. */
	private function length(VEvent $event): int {
		$utc = new DateTimeZone('UTC');
		$start = $event->DTSTART->getDateTime($utc);
		if ($event->DTEND instanceof DateProperty) { return $event->DTEND->getDateTime($utc)->getTimestamp() - $start->getTimestamp(); }
		if (isset($event->DURATION)) { return $start->add($event->DURATION->getDateInterval())->getTimestamp() - $start->getTimestamp(); }
		return $event->DTSTART->hasTime() ? 0 : 86400;
	}
}
