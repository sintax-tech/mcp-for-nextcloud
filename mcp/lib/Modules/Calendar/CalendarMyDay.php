<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\CalendarEventPolicy;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Modules\Calendar\Presentation\AgendaView;
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Tools\ListEvents;
use OCA\Mcp\Platform\Dav\CalDavDayObjects;
use OCA\Mcp\Platform\MyDay\MyDayCalendarRead;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\InvalidDataException;

/** Bounded Calendar read for My Day, using the Agenda classification and participation projection. */
final class CalendarMyDay implements MyDayCalendarRead {
	public const MAX_CALENDARS = 10;
	public const MAX_OBJECTS = 32;

	public function __construct(
		private ToolAccess $access,
		private ScopedCalendarAccess $calendars,
		private CalDavDayObjects $objects,
		private EventRepository $events,
		private Classification $classification,
		private EventExpander $expander,
		private EventMapper $mapper,
		private AgendaView $agenda,
	) {}

	/** {@inheritDoc} */
	public function today(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array {
		try {
			if (!$this->access->allowed(ListEvents::definition()->toArray(), $userId)) {
				return null;
			}
		} catch (GrantUnknown) {
			return null;
		}
		$policy = $this->events->policySnapshot();
		$calendars = $this->calendars->visible($userId);
		$partial = count($calendars) > self::MAX_CALENDARS;
		$calendars = array_slice($calendars, 0, self::MAX_CALENDARS);
		$calendarCount = count($calendars);
		$limit = max(1, min(50, $limit));
		$items = [];

		foreach ($calendars as $index => $calendar) {
			$budget = intdiv(self::MAX_OBJECTS, $calendarCount) + (int)($index < self::MAX_OBJECTS % $calendarCount);
			$rows = $this->objects->events($calendar, $dayStart, $dayEnd, $budget + 1);
			$partial = $partial || count($rows) > $budget;
			foreach (array_slice($rows, 0, $budget) as $row) {
				$object = $this->events->parse($row['data']);
				if ($object === null) {
					$partial = true;
					continue;
				}
				$object = CalendarEventPolicy::visibleSeries($object, $policy, $userId, $calendar->ownerId);
				$zone = CalendarEventPolicy::timezone($calendar, $object, $policy, $userId);
				$included = CalendarEventPolicy::include($policy, $userId, $calendar->ownerId, $zone);
				try {
					$page = $this->expander->page($object, $dayStart, $dayEnd, 0, $limit, $zone,
						fn (VEvent $event): bool => $this->classification->visibilityOf($event, $object, $calendar, $userId) !== Classification::HIDDEN
							&& $included($event));
				} catch (CalendarException | InvalidDataException) {
					$partial = true;
					continue;
				}
				$partial = $partial || $page['hasMore'];
				foreach ($page['items'] as $occurrence) {
					$items[] = $occurrence + ['calendar' => $calendar, 'visibility' => $this->classification->visibilityOf($occurrence['event'], $object, $calendar, $userId)];
				}
			}
		}
		usort($items, fn (array $a, array $b): int =>
			($this->mapper->isAllDay($b['event']) <=> $this->mapper->isAllDay($a['event']))
			?: ($a['start'] <=> $b['start']));
		$identity = null;
		$resolved = false;
		$events = [];
		foreach (array_slice($items, 0, $limit) as ['event' => $event, 'start' => $start, 'end' => $end, 'calendar' => $calendar, 'visibility' => $visibility]) {
			if (!$resolved && $visibility === Classification::FULL) {
				$identity = $this->agenda->participation($userId);
				$resolved = true;
			}
			$row = $this->mapper->toItem($event, $start, $end, $calendar, $visibility);
			$events[] = $this->agenda->event($row, $event, $calendar, $visibility, $identity, $userId);
		}
		return ['count' => count($items), 'events' => $events, 'truncated' => $partial || count($items) > $limit, 'scanLimited' => $partial];
	}
}
