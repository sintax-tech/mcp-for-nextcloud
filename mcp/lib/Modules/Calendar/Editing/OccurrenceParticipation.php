<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\OccurrenceMessages;
use Sabre\VObject\Property;

/** Validates and changes only the existing attendee property belonging to the authenticated actor. */
final class OccurrenceParticipation {
	/** Native participation answers supported without delegation fields. */
	public const STATUSES = ['NEEDS-ACTION', 'ACCEPTED', 'TENTATIVE', 'DECLINED'];
	/** Inputs permitted in an RSVP-only update; no other mutation may accompany it. */
	private const INPUTS = ['calendar', 'uid', 'recurrenceId', 'participationStatus', 'send_invitations', 'etag', 'confirm', 'confirm_shared'];

	/** @param AttendeeResolver $attendees Existing native lookup of the actor's account address. */
	public function __construct(private AttendeeResolver $attendees) {}

	/**
	 * @param StoredEvent $stored Admitted object, used only for an inherited ORGANIZER.
	 * @param LocatedOccurrence $selected Target original instance.
	 * @param array<string, mixed> $arguments RSVP-only update.
	 * @param string $userId Authenticated actor, never an attendee supplied by the caller.
	 * @return Property Exactly one existing ATTENDEE property, without mutating it.
	 * @throws CalendarArgumentException On mixed mutations or unsupported PARTSTAT.
	 * @throws CalendarException When the actor is not already invited or no unambiguous organizer exists.
	 */
	public function validate(StoredEvent $stored, LocatedOccurrence $selected, array $arguments, string $userId): Property {
		if (array_diff(array_keys($arguments), self::INPUTS) !== []) {
			throw new CalendarArgumentException(OccurrenceMessages::participationOnly(), 'participationStatus', OccurrenceMessages::participationOnly());
		}
		if (!in_array($arguments['participationStatus'] ?? null, self::STATUSES, true)) {
			throw new CalendarArgumentException(OccurrenceMessages::invalidParticipation(), 'participationStatus', OccurrenceMessages::invalidParticipation());
		}
		$organizer = $selected->event->ORGANIZER ?? $stored->master()?->ORGANIZER;
		$actor = 'mailto:' . strtolower($this->attendees->organizer($userId)['email']);
		$matches = [];
		foreach ($selected->event->select('ATTENDEE') as $attendee) {
			if (strtolower((string)$attendee) === $actor) { $matches[] = $attendee; }
		}
		if ($organizer === null || !str_starts_with(strtolower((string)$organizer), 'mailto:') || strtolower((string)$organizer) === $actor || count($matches) !== 1) {
			throw CalendarException::blocked(OccurrenceMessages::notAttendee());
		}
		return $matches[0];
	}

	/**
	 * @param StoredEvent $stored Admitted object.
	 * @param LocatedOccurrence $selected Target original instance.
	 * @param array<string, mixed> $arguments RSVP-only update.
	 * @param string $userId Authenticated actor.
	 * @return array{email:string, before:string, after:string} The only changed field, for the preview.
	 */
	public function apply(StoredEvent $stored, LocatedOccurrence $selected, array $arguments, string $userId): array {
		$property = $this->validate($stored, $selected, $arguments, $userId);
		$before = (string)($property['PARTSTAT'] ?? 'NEEDS-ACTION');
		$property['PARTSTAT'] = $arguments['participationStatus'];
		return ['email' => (string)$property, 'before' => $before, 'after' => $arguments['participationStatus']];
	}
}
