<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Composing\EventGuestChange;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventAlarms, EventAvailability, EventBuilder};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, OccurrenceMessages, RecurrenceMessages};
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\TimeZoneUtil;

/** Changes one already admitted component; it never edits the master or dispatches a DAV request. */
final class OccurrenceEdit {
	/**
	 * @param EventBuilder $builder Existing text, timing, participants and change-stamp writer.
	 * @param DateInput $dates Strict parsing of public timing arguments.
	 * @param AttendeeResolver $attendees Internal attendee IDs resolved through the native account directory.
	 * @param EventGuestChange|null $guestChanges Optional external partition admission and released attendee replacement.
	 */
	public function __construct(private EventBuilder $builder, private DateInput $dates, private AttendeeResolver $attendees, private ?EventGuestChange $guestChanges = null) {}

	/**
	 * @param StoredEvent $stored Mutable proposal, separate from the before snapshot.
	 * @param LocatedOccurrence $selected Original identity and existing or generated component in this proposal.
	 * @param array<string, mixed> $arguments Validated occurrence fields.
	 * @param string $userId Admitted actor, never an impersonated organizer.
	 * @param DateTimeImmutable $now Change-stamp time.
	 * @return array{email:string, before:string, after:string}|null Own participation change for the preview, otherwise null.
	 * @throws CalendarArgumentException When occurrence and series edits are mixed, or timing/guests/reminders are invalid.
	 * @throws CalendarException When an imported component has ambiguous recurrence or timezone data.
	 */
	public function apply(StoredEvent $stored, LocatedOccurrence $selected, array $arguments, string $userId, DateTimeImmutable $now): ?array {
		if (!array_key_exists('participationStatus', $arguments) && array_key_exists('recurrence', $arguments)) {
			throw new CalendarArgumentException(OccurrenceMessages::seriesArguments(), 'recurrence', OccurrenceMessages::seriesArguments());
		}
		if (array_intersect_key($arguments, array_flip(['start', 'end', 'allDay', 'timeZone', 'summary', 'description', 'location', 'attendees', 'external_guests', 'alarms', 'availability', 'participationStatus'])) === []) {
			throw new CalendarArgumentException(CalendarMessages::noFieldGiven());
		}
		$event = $selected->event;
		if (isset($event->RRULE) || isset($event->RDATE) || isset($event->EXDATE)) {
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
		$participation = null;
		if (array_key_exists('participationStatus', $arguments)) {
			$participation = (new OccurrenceParticipation($this->attendees))->apply($stored, $selected, $arguments, $userId);
		} else {
			$timing = array_intersect_key($arguments, array_flip(['start', 'end', 'allDay', 'timeZone']));
			if ($timing !== []) {
				$zone = $this->zone($event, $stored);
				$this->builder->setTiming($event, (new EventTimingChange($this->builder, $this->dates))->merge($event, $timing, $zone));
			}
			$this->builder->setText($event, array_intersect_key($arguments, array_flip(['summary', 'description', 'location'])));
			if ($this->guestChanges !== null) { $this->guestChanges->apply($event, $arguments, $userId); }
			elseif (array_key_exists('external_guests', $arguments)) { throw CalendarException::blocked(CalendarMessages::DAV_FAILURE); }
			elseif (array_key_exists('attendees', $arguments)) { $this->guests($event, $arguments['attendees'], $userId); }
			EventAlarms::apply($event, $arguments);
			EventAvailability::apply($event, $arguments);
		}
		$selected->id->applyTo($event);
		if ($participation === null) { $this->builder->touch($event, $now); }
		if (!$selected->existing) { $stored->vcalendar->add($event); }
		return $participation;
	}

	/**
	 * @param VEvent $event Selected component before its timing changes.
	 * @param StoredEvent $stored Original VTIMEZONE context.
	 * @return DateTimeZone|null Original native-resolved zone, or null for UTC/floating/DATE.
	 * @throws CalendarException When the native timezone cannot be resolved safely.
	 */
	private function zone(VEvent $event, StoredEvent $stored): ?DateTimeZone {
		if (!$event->DTSTART->hasTime() || !isset($event->DTSTART['TZID'])) { return null; }
		$tzid = (string)$event->DTSTART['TZID'];
		try { $zone = TimeZoneUtil::getTimeZone($tzid, $stored->vcalendar, true); }
		catch (\Throwable) { $zone = null; }
		if ($zone === null || !in_array($zone->getName(), DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
			throw CalendarException::conflict(RecurrenceMessages::seriesZoneUnknown($tzid));
		}
		return $zone;
	}

	/** @param VEvent $event Selected component. @param list<string> $uids New attendee IDs. @param string $userId Admitted actor. @return void Other components and any existing ORGANIZER stay untouched. */
	private function guests(VEvent $event, array $uids, string $userId): void {
		if ($uids === []) { unset($event->ATTENDEE); return; }
		$organizer = isset($event->ORGANIZER) ? clone $event->ORGANIZER : null;
		$actor = $this->attendees->organizer($userId);
		$this->builder->setAttendees($event, $this->attendees->resolve($uids, $userId), $actor['email'], $actor['displayName']);
		if ($organizer !== null) { unset($event->ORGANIZER); $event->add($organizer); }
	}
}
