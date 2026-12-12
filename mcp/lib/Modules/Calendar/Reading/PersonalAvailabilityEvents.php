<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Reading;

use OCA\Mcp\Platform\Text\VisibleText;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\AvailabilityIntervals;
use OCA\Mcp\Modules\Calendar\Integration\SchedulingAddresses;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarEventPolicy, CalendarStore, Classification, EventExpander, EventRepository, OccurrenceRecurrenceIdReader, ScopedCalendarAccess, SubscriptionStore};
use OCP\IUser;
use RuntimeException;
use Sabre\VObject\Component\VEvent;

/** Reads the same scoped CalDAV occurrences as calendar_list_events, projecting only availability facts. */
final class PersonalAvailabilityEvents {
	/**
	 * @param ScopedCalendarAccess $access Actor's native, scoped and non-excluded calendars.
	 * @param CalendarStore $store Native calendar objects.
	 * @param SubscriptionStore $subscriptions Local cache of subscribed calendars.
	 * @param EventRepository $events Parser and complete item-exclusion policy.
	 * @param EventExpander $expander Shared timezone and recurrence expansion.
	 * @param Classification $classification Visibility of each occurrence and its title.
	 * @param SchedulingAddresses $addresses Native identity of the authenticated actor only.
	 */
	public function __construct(
		private ScopedCalendarAccess $access,
		private CalendarStore $store,
		private SubscriptionStore $subscriptions,
		private EventRepository $events,
		private EventExpander $expander,
		private Classification $classification,
		private SchedulingAddresses $addresses,
	) {}

	/**
	 * @param IUser $actor Authenticated actor with the Calendar read grant.
	 * @param DateTimeImmutable $from Start of the first possible check.
	 * @param DateTimeImmutable $to End of the last possible check.
	 * @return PersonalAvailability Complete participation projection, or an exception before publishing partial data.
	 * @throws RuntimeException When the read cannot finish within the Calendar listing limit or native data is invalid.
	 */
	public function read(IUser $actor, DateTimeImmutable $from, DateTimeImmutable $to): PersonalAvailability {
		$uid = $actor->getUID();
		$principal = 'principals/users/' . $uid;
		$rule = EventParticipation::forActor($actor, $this->addresses);
		$policy = $this->events->policySnapshot();
		$busy = $informative = $withheld = [];
		$remaining = ListEventsHandler::MAX_ITEMS;
		$occurrencesLeft = ListEventsHandler::MAX_ITEMS;
		$recurrenceIds = new OccurrenceRecurrenceIdReader();
		$window = [$from->getTimestamp(), $to->getTimestamp()];
		$coverage = $this->access->visibleWithCoverage($uid);
		foreach ($coverage['calendars'] as $calendar) {
			$store = $calendar->subscription ? $this->subscriptions : $this->store;
			$uris = $store->eventUrisInRange($calendar->id, $from, $to);
			if (count($uris) > $remaining) throw new RuntimeException('Personal availability object limit exceeded');
			$remaining -= count($uris);
			$owned = !$calendar->subscription && $calendar->ownerPrincipal === $principal;
			foreach ($store->objects($calendar->id, $uris) as $row) {
				$object = $this->events->parse($row['data']);
				if ($object === null) throw new RuntimeException('Personal availability object unreadable');
				try {
					$readable = $calendar->ownedByOther($uid)
						? fn (VEvent $event): bool => $this->classification->visibilityOf($event, $object, $calendar, $uid) !== Classification::HIDDEN
						: null;
					if ($readable !== null && array_filter($object->select('VEVENT'), $readable) === []) continue;
					// Expand the original once so policy can keep denied occurrences as internal blockers.
					$zone = CalendarEventPolicy::timezone($calendar, $object, $policy, $uid);
					$admitted = CalendarEventPolicy::include($policy, $uid, $calendar->ownerId, $zone);
					foreach ($this->expander->occurrences($object, $from, $to, $zone, $readable) as $occurrence) {
						$event = $occurrence['event'];
						$range = AvailabilityIntervals::overlap($window, [$occurrence['start']->getTimestamp(), $occurrence['end']->getTimestamp()]);
						if ($range === null) continue;
						if ($occurrencesLeft-- === 0) {
							throw new RuntimeException('Personal availability occurrence limit exceeded');
						}
						if (!$admitted($event)) {
							if (EventParticipation::canBlockTime($event)) $withheld[] = $range;
							continue;
						}
						$state = $rule->classify($event, $owned);
						if ($state === null) continue;
						if ($state === 'busy') {
							$busy[] = $range;
						} else {
							$key = $recurrenceIds->fromEvent($event, $zone)->key() . ':' . (string)$event->UID;
							if (isset($informative[$key]) && (!$owned || $informative[$key]['owned'])) continue;
							$titleHidden = $this->classification->visibilityOf($event, $object, $calendar, $uid) !== Classification::FULL;
							$informative[$key] = [
								'range' => $range, 'title' => $titleHidden ? '' : VisibleText::markControls((string)($event->SUMMARY ?? '')),
								'title_hidden' => $titleHidden, 'calendar' => VisibleText::markControls($calendar->name), 'reason' => $state, 'owned' => $owned,
							];
						}
					}
				} finally {
					$object->destroy();
				}
			}
		}
		return new PersonalAvailability($busy, array_values($informative), $withheld, $coverage['ownComplete']);
	}
}
