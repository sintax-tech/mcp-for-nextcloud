<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use Sabre\VObject\Component\VEvent;

/** Applies the released attendee replacement, followed by the optional external partition replacement. */
final class EventGuestChange {
	/** @param AttendeeResolver $internal Released UID admission. @param ExternalGuestAdmission $external Extra grant and email admission. @param InvitableGuestAccounts $accounts Native visible-account classification. @param EventBuilder $builder Existing participant builder. */
	public function __construct(private AttendeeResolver $internal, private ExternalGuestAdmission $external, private InvitableGuestAccounts $accounts, private EventBuilder $builder) {}

	/** @param VEvent $event Admitted mutable event. @param array<string,mixed> $arguments Requested patches. @param string $actor Organizer actor. @return void */
	public function apply(VEvent $event, array $arguments, string $actor): void {
		$replaceInternal = array_key_exists('attendees', $arguments);
		$replaceExternal = array_key_exists('external_guests', $arguments);
		if (!$replaceInternal && !$replaceExternal) { return; }
		if (!$replaceExternal) {
			$this->replaceInternal($event, $arguments['attendees'], $actor);
			return;
		}
		$oldExternal = [];
		$statuses = [];
		foreach ($event->select('ATTENDEE') as $property) {
			$email = (string)preg_replace('/^mailto:/i', '', (string)$property);
			$statuses[strtolower($email)] = (string)($property['PARTSTAT'] ?? 'NEEDS-ACTION');
			if ($this->accounts->find($email) === null) { $oldExternal[] = clone $property; }
		}
		if ($replaceExternal && $oldExternal !== []) { $this->external->assertSending(($arguments['send_invitations'] ?? false) === true); }
		$external = $replaceExternal
			? $this->external->resolve($arguments['external_guests'], $actor, ($arguments['send_invitations'] ?? false) === true, $this->internal)
			: null;
		if ($replaceInternal) {
			$this->replaceInternal($event, $arguments['attendees'], $actor);
		} elseif ($replaceExternal) {
			foreach ($event->select('ATTENDEE') as $property) {
				if (in_array(strtolower((string)$property), array_map(static fn ($p) => strtolower((string)$p), $oldExternal), true)) {
					$event->remove($property);
				}
			}
		}
		if ($external !== [] && !isset($event->ORGANIZER)) {
			$organizer = $this->internal->organizer($actor);
			$event->add('ORGANIZER', 'mailto:' . $organizer['email'], ['CN' => $organizer['displayName']]);
		}
		foreach ($external as $guest) {
			$event->add('ATTENDEE', 'mailto:' . $guest['email'], ['CN' => $guest['email'], 'CUTYPE' => 'INDIVIDUAL',
				'ROLE' => 'REQ-PARTICIPANT', 'PARTSTAT' => $statuses[$guest['email']] ?? 'NEEDS-ACTION', 'RSVP' => 'TRUE']);
		}

		$seen = [];
		foreach ($event->select('ATTENDEE') as $property) {
			$email = strtolower((string)$property);
			if (isset($seen[$email])) { throw new CalendarArgumentException(CalendarMessages::attendeesInvalid()); }
			$seen[$email] = true;
		}
		if (count($seen) > AttendeeResolver::MAX_ATTENDEES) {
			throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
		}
	}

	/** @param VEvent $event Admitted component. @param list<string> $uids Replacement internal UIDs. @param string $actor Organizer actor. @return void Released full-list replacement. */
	private function replaceInternal(VEvent $event, array $uids, string $actor): void {
		$guests = $this->internal->resolve($uids, $actor);
		if ($guests === []) {
			unset($event->ATTENDEE);
			return;
		}
		$organizer = $this->internal->organizer($actor);
		$this->builder->setAttendees($event, $guests, $organizer['email'], $organizer['displayName']);
	}
}
