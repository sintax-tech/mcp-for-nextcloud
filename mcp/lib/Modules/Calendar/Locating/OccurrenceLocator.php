<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Sabre\VObject\Recur\NoInstancesException;

/** Locates by typed original identity; only Sabre expands the series and its normal finite ceiling bounds every walk. */
final class OccurrenceLocator {
	/**
	 * @param StoredEvent $stored Object already admitted by native visibility, scope, classification and ETag checks.
	 * @param string $recurrenceId Original DATE or instant, not the current DTSTART of a moved exception.
	 * @return LocatedOccurrence Existing override or one unattached native expansion, without mutating the object.
	 * @throws CalendarException If absent, excluded, duplicated or beyond the native expansion limit.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException If the selector's value type is wrong.
	 */
	public function find(StoredEvent $stored, string $recurrenceId): LocatedOccurrence {
		$master = $stored->master();
		if (!$stored->recurring() || $master === null) { throw CalendarException::notFound(); }
		$id = OccurrenceId::parse($recurrenceId, $master, $stored->vcalendar);
		$uid = (string)$master->UID;
		$matching = [];
		foreach ($stored->vcalendar->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if ((string)$event->UID !== $uid || $rid === null) { continue; }
			// A wrongly typed exception can coexist with the real occurrence in Sabre. Adding another would preserve
			// that ambiguity. A RANGE exception changes later instances too, so it is never an isolated override.
			if (!$rid instanceof DateProperty || $rid->hasTime() !== $master->DTSTART->hasTime() || isset($rid['RANGE'])) {
				throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
			}
			if ($id->matches($rid)) { $matching[] = $event; }
		}
		if (count($matching) > 1) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		if ($matching !== []) { return new LocatedOccurrence($id, $matching[0], true); }
		// Moved overrides are ordered by their current DTSTART by Sabre. Remove them from this membership query only:
		// a RID already matched above; an untouched occurrence must exist in the master's native RRULE/RDATE minus EXDATE.
		$plain = clone $stored->vcalendar;
		foreach ($plain->select('VEVENT') as $event) {
			if (isset($event->{'RECURRENCE-ID'})) { $plain->remove($event); }
		}
		try {
			$iterator = new EventIterator($plain, $uid, new DateTimeZone('UTC'));
			while ($iterator->valid()) {
				$instant = $iterator->getDtStart()->getTimestamp();
				if ($instant > $id->date->getTimestamp()) { break; }
				if ($instant === $id->date->getTimestamp()) {
					$event = $iterator->getEventObject();
					unset($event->{'RECURRENCE-ID'});
					$event->add($id->property());
					return new LocatedOccurrence($id, $event, false);
				}
				$iterator->next();
			}
		} catch (NoInstancesException) {
			throw CalendarException::notFound();
		} catch (MaxInstancesExceededException) {
			throw CalendarException::limit(CalendarMessages::expansionLimit());
		}
		throw CalendarException::notFound();
	}
}
