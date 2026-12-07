<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * Counts the future exceptions a proposed new series would no longer hold exactly: an override or an EXDATE whose
 * identity is not a nominal instance of the new series (moved pattern, new end), an override that repeats another
 * one's identity, and a migrated EXDATE or RDATE the requested changes dropped. Nothing is remapped by position or
 * approximated; the caller refuses any count above zero.
 */
final class SplitIdentities {
	/**
	 * @param NominalSet $nominal Native membership of identities in a series.
	 * @param ExplicitDates $dates RDATE and EXDATE values.
	 * @param IntendedRange $range End of one occurrence by the master's duration.
	 * @param PeriodAtStart $startPeriod A PERIOD at the start must be the same occurrence.
	 */
	public function __construct(private NominalSet $nominal, private ExplicitDates $dates = new ExplicitDates(), private IntendedRange $range = new IntendedRange(),
		private PeriodAtStart $startPeriod = new PeriodAtStart()) {}

	/**
	 * @param VCalendar $series Proposed new object, after the requested changes.
	 * @param string $uid UID of the new series.
	 * @return int Overrides and EXDATE values that lost their exact identity.
	 * @throws CalendarException When the new series has no single master or its repetition cannot be read.
	 */
	public function affected(VCalendar $series, string $uid): int {
		[$master, $overrides] = $this->parts($series, $uid);
		$affected = 0;
		$seen = [];
		foreach ($overrides as $rid) {
			if (!$rid instanceof DateProperty || $rid->hasTime() !== $master->DTSTART->hasTime()) { ++$affected; continue; }
			$key = InstanceKey::of($rid);
			if (isset($seen[$key]) || !$this->nominal->contains($master, $key)) { ++$affected; }
			$seen[$key] = true;
		}
		foreach ($this->nominal->excluded($master) as $key) {
			if (!$this->nominal->contains($master, $key)) { ++$affected; }
		}
		return $affected;
	}

	/**
	 * @param VCalendar $migrated The new object as the split migrated it, before any requested change.
	 * @param VCalendar $series Proposed new object, after the requested changes.
	 * @param string $uid UID of the new series.
	 * @return int Migrated EXDATE values the proposal no longer excludes, and migrated RDATE values that are no longer an
	 *             occurrence or, for a PERIOD, no longer end when it did.
	 * @throws CalendarException When either object has no single master or its repetition cannot be read.
	 */
	public function lost(VCalendar $migrated, VCalendar $series, string $uid): int {
		[$before] = $this->parts($migrated, $uid);
		[$after] = $this->parts($series, $uid);
		$lost = count(array_diff($this->nominal->excluded($before), $this->nominal->excluded($after)));
		$periods = $this->dates->periodEnds($before);
		$kept = $this->dates->periodEnds($after);
		foreach ($this->dates->keys($before, 'RDATE') as $key) {
			if (!$this->nominal->contains($after, $key)) { ++$lost; continue; }
			// Same type, start and end: a PERIOD stays one only while some occurrence of that start still ends with it.
			if (isset($periods[$key]) && ($kept[$key] ?? $this->range->end($after, IntendedRange::start($key))) !== $periods[$key]) { ++$lost; }
		}
		return $lost;
	}

	/**
	 * @param VCalendar $series Proposed new object, after the requested changes.
	 * @param string $uid UID of the new series.
	 * @return void A PERIOD at its final start still ends with the occurrence that start defines.
	 * @throws CalendarException Generic conflict when it does not, or when periods of one start disagree.
	 */
	public function assertStartPeriod(VCalendar $series, string $uid): void {
		[$master] = $this->parts($series, $uid);
		$this->startPeriod->assertSameOccurrence($master);
	}

	/**
	 * @param VCalendar $series Proposed new object, after the requested changes.
	 * @param string $uid UID of the new series.
	 * @param VCalendar $migrated The new object as the split migrated it, before any requested change.
	 * @return array{exceptions:int, additionalDates:int, exceptDates:int, requestedDates:int, requestedExceptDates:int} Overrides the new
	 *         series holds, the RDATE and EXDATE values it keeps from the migration, and the ones the call adds.
	 * @throws CalendarException When either object has no single master or a value cannot be read.
	 */
	public function counts(VCalendar $series, string $uid, VCalendar $migrated): array {
		[$master, $overrides] = $this->parts($series, $uid);
		[$before] = $this->parts($migrated, $uid);
		$dates = array_unique($this->dates->keys($master, 'RDATE'));
		$excluded = array_unique($this->nominal->excluded($master));
		$fromDates = array_intersect($dates, $this->dates->keys($before, 'RDATE'));
		$fromExcluded = array_intersect($excluded, $this->nominal->excluded($before));
		return ['exceptions' => count($overrides), 'additionalDates' => count($fromDates), 'exceptDates' => count($fromExcluded),
			'requestedDates' => count($dates) - count($fromDates), 'requestedExceptDates' => count($excluded) - count($fromExcluded)];
	}

	/**
	 * @param VCalendar $series Object.
	 * @param string $uid UID of its series.
	 * @return array{VEvent, list<mixed>} Its only master and the RECURRENCE-ID of every override.
	 * @throws CalendarException Without exactly one master.
	 */
	private function parts(VCalendar $series, string $uid): array {
		$master = null;
		$overrides = [];
		foreach ($series->select('VEVENT') as $event) {
			if ((string)$event->UID !== $uid) { continue; }
			if (!isset($event->{'RECURRENCE-ID'})) {
				if ($master !== null) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
				$master = $event;
				continue;
			}
			$overrides[] = $event->{'RECURRENCE-ID'};
		}
		if (!$master instanceof VEvent) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		return [$master, $overrides];
	}
}
