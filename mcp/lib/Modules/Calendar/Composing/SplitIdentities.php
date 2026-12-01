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
 * identity is not a nominal instance of the new series (moved pattern, new end) and an override that repeats another
 * one's identity. Nothing is remapped by position or approximated; the caller refuses any count above zero.
 */
final class SplitIdentities {
	/** @param NominalSet $nominal Native membership of identities in a series. */
	public function __construct(private NominalSet $nominal) {}

	/**
	 * @param VCalendar $series Proposed new object, after the requested changes.
	 * @param string $uid UID of the new series.
	 * @return int Overrides and EXDATE values that lost their exact identity.
	 * @throws CalendarException When the new series has no single master or its repetition cannot be read.
	 */
	public function affected(VCalendar $series, string $uid): int {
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
}
