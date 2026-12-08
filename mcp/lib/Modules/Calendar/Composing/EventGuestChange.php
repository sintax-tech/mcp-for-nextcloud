<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use Sabre\VObject\Component\VEvent;

/** Applies the released attendee replacement, combined with explicit external addresses. */
final class EventGuestChange {
	/** @param AttendeeResolver $internal Released UID admission. @param ExternalGuestAdmission $external Extra grant and email admission. @param EventBuilder $builder Existing participant builder. */
	public function __construct(private AttendeeResolver $internal, private ExternalGuestAdmission $external, private EventBuilder $builder) {}

	/** @param array<string,mixed> $arguments Update arguments. @return void External input defines a complete list alongside the explicit UID list. */
	public function requireCompleteUpdate(array $arguments): void {
		if (array_key_exists('external_guests', $arguments) && !array_key_exists('attendees', $arguments)) {
			$message = Translator::t('On update, external_guests requires attendees in the same request. Use attendees:[] for no internal accounts; both lists replace all guests.');
			throw new CalendarArgumentException($message, 'external_guests', $message);
		}
	}

	/** @param VEvent $event Admitted mutable event. @param array<string,mixed> $arguments Requested patches. @param string $actor Organizer actor. @return void */
	public function apply(VEvent $event, array $arguments, string $actor): void {
		$replaceInternal = array_key_exists('attendees', $arguments);
		$replaceExternal = array_key_exists('external_guests', $arguments);
		if (!$replaceInternal && !$replaceExternal) { return; }
		if (!$replaceExternal) {
			$this->replaceInternal($event, $arguments['attendees'], $actor);
			return;
		}
		$statuses = [];
		foreach ($event->select('ATTENDEE') as $property) {
			$statuses[strtolower((string)preg_replace('/^mailto:/i', '', (string)$property))] = (string)($property['PARTSTAT'] ?? 'NEEDS-ACTION');
		}
		$external = $this->external->resolve($arguments['external_guests'], $actor, ($arguments['send_invitations'] ?? false) === true, $this->internal);
		$this->replaceInternal($event, $arguments['attendees'] ?? [], $actor);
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
		if (isset($event->ORGANIZER)) {
			$replacement = clone $event;
			$this->builder->setAttendees($replacement, $guests, $organizer['email'], $organizer['displayName']);
			unset($event->ATTENDEE);
			foreach ($replacement->select('ATTENDEE') as $attendee) { $event->add(clone $attendee); }
		} else {
			$this->builder->setAttendees($event, $guests, $organizer['email'], $organizer['displayName']);
		}
	}
}
