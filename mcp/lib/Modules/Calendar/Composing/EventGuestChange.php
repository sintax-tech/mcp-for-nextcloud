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
use Sabre\VObject\Component\{VCalendar, VEvent};

/** Replaces attendees and keeps the writing account as organizer when the new list has guests. */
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

	/**
	 * @param VEvent $event Admitted mutable event.
	 * @param array<string,mixed> $arguments Requested patches.
	 * @param string $actor Organizer actor.
	 * @param VCalendar|null $series Whole series when the caller is changing its master.
	 * @param bool $keepExistingOrganizer Retain the selected occurrence organizer, including an inherited organizer.
	 * @return list<array{uid:string, email:string, displayName:string, kind:string}> Admitted external guests for the proposal.
	 */
	public function apply(VEvent $event, array $arguments, string $actor, ?VCalendar $series = null, bool $keepExistingOrganizer = false): array {
		$includesExternal = array_key_exists('external_guests', $arguments);
		if (!array_key_exists('attendees', $arguments) && !$includesExternal) {
			return [];
		}

		$external = $includesExternal
			? $this->external->resolve($arguments['external_guests'], $actor, ($arguments['send_invitations'] ?? false) === true, $this->internal)
			: [];
		$guests = [...$this->internal->resolve($arguments['attendees'] ?? [], $actor), ...$external];
		if ($includesExternal) {
			$addresses = array_map('strtolower', array_column($guests, 'email'));
			if (count($addresses) > AttendeeResolver::MAX_ATTENDEES || count(array_unique($addresses)) !== count($addresses)) {
				throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
			}
		}
		if ($guests === []) {
			unset($event->ATTENDEE);
			return [];
		}

		$previous = (string)$event->ORGANIZER;
		$organizer = $this->internal->organizer($actor);
		$this->builder->setAttendees($event, $guests, $organizer['email'], $organizer['displayName'], $keepExistingOrganizer);
		if ($series !== null && $previous !== '' && strcasecmp($previous, (string)$event->ORGANIZER) !== 0) {
			// Sabre requires one organizer across a series. Migrate explicit copies of the former organizer.
			foreach ($series->select('VEVENT') as $component) {
				$property = $component->ORGANIZER;
				if ($component === $event || $property === null || strcasecmp((string)$property, $previous) !== 0) {
					continue;
				}
				foreach (array_keys($property->parameters()) as $name) {
					unset($property[$name]);
				}
				$property->setValue((string)$event->ORGANIZER);
				$property['CN'] = $organizer['displayName'];
			}
		}
		return $external;
	}
}
