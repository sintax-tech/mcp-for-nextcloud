<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;

/** Additional occurrence authority; neither ownership of the calendar nor the existing edit grant implies it. */
final class OccurrencePolicy {
	/** Independent operation, denied by default when it is added to the reserved grant catalog. */
	public const OPERATION = 'occurrence.edit';

	/** @param GrantPolicy $grants Current fail-closed grant policy. @param AttendeeResolver $attendees Acting account's native address. */
	public function __construct(private GrantPolicy $grants, private AttendeeResolver $attendees) {}

	/**
	 * @param string $userId Authenticated actor.
	 * @return void Rechecks all three grants before parsing or locating the requested identity.
	 * @throws CalendarException On any missing grant.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When policy is unreadable, never treated as permission.
	 */
	public function requireGrants(string $userId): void {
		foreach (['edit', 'recurrence', self::OPERATION] as $operation) {
			if (!$this->grants->granted($userId, 'calendar', $operation)) {
				throw CalendarException::blocked(ArgumentGrants::message('recurrenceId', 'calendar.' . $operation));
			}
		}
	}

	/**
	 * @param StoredEvent $stored Entire admitted object, including participants of other exceptions.
	 * @param LocatedOccurrence $selected Original occurrence to edit.
	 * @param string $userId Authenticated actor.
	 * @param array<string, mixed> $arguments Requested organizer mutation or RSVP-only answer.
	 * @return void Organizer authority when guests are present or proposed, or an existing actor ATTENDEE for RSVP-only answers.
	 * @throws CalendarException If invited data has no organizer or the actor is not its organizer.
	 */
	public function requireRole(StoredEvent $stored, LocatedOccurrence $selected, string $userId, array $arguments): void {
		if (array_key_exists('participationStatus', $arguments)) {
			(new OccurrenceParticipation($this->attendees))->validate($stored, $selected, $arguments, $userId);
			return;
		}
		$invited = false;
		foreach ($stored->vcalendar->select('VEVENT') as $event) {
			if (isset($event->ATTENDEE)) { $invited = true; break; }
		}
		if (!$invited && empty($arguments['attendees']) && empty($arguments['external_guests'])) { return; }
		$master = $stored->master();
		$organizer = $master?->ORGANIZER;
		$instanceOrganizer = $selected->event->ORGANIZER ?? $organizer;
		if (!$invited && $organizer === null && $instanceOrganizer === null) { return; }
		$actor = 'mailto:' . strtolower($this->attendees->organizer($userId)['email']);
		if (($invited && $organizer === null)
			|| ($organizer !== null && strcasecmp((string)$organizer, $actor) !== 0)
			|| ($instanceOrganizer !== null && strcasecmp((string)$instanceOrganizer, $actor) !== 0)) {
			throw CalendarException::blocked(CalendarMessages::notOrganizer());
		}
	}
}
