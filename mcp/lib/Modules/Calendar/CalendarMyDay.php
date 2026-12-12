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
use OCA\Mcp\Platform\Dav\Calendar;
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
		[$batches, $scanLimited] = $this->candidates($calendars, $dayStart, $dayEnd);
		$partial = $partial || $scanLimited;
		$limit = max(1, min(50, $limit));
		$items = [];

		foreach ($batches as $index => $rows) {
			$calendar = $calendars[$index];
			foreach ($rows as $row) {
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

	/**
	 * Gives each calendar an initial share before spending unused capacity on continuations.
	 *
	 * @param list<Calendar> $calendars already admitted calendars within the calendar cap
	 * @param DateTimeImmutable $from inclusive start of the occurrence window
	 * @param DateTimeImmutable $to exclusive end of the occurrence window
	 * @return array{array<int,list<array{data:string}>>, bool} candidate rows by calendar position and whether any remain
	 */
	private function candidates(array $calendars, DateTimeImmutable $from, DateTimeImmutable $to): array {
		$count = count($calendars);
		$batches = $pending = [];
		$remaining = self::MAX_OBJECTS;
		foreach ($calendars as $index => $calendar) {
			$share = intdiv(self::MAX_OBJECTS, $count) + (int)($index < self::MAX_OBJECTS % $count);
			$rows = $this->objects->events($calendar, $from, $to, $share + 1);
			if (count($rows) > $share) {
				$pending[$index] = array_pop($rows);
			}
			$batches[$index] = $rows;
			$remaining -= count($rows);
		}

		$partial = false;
		foreach ($pending as $index => $lookahead) {
			if ($remaining === 0) {
				return [$batches, true];
			}
			// Reuse the first lookahead as a candidate. A full continuation leaves one new lookahead.
			$rows = $this->objects->events($calendars[$index], $from, $to, $remaining, $lookahead);
			$partial = $partial || count($rows) === $remaining;
			$rows = array_slice($rows, 0, $remaining - 1);
			array_push($batches[$index], $lookahead, ...$rows);
			$remaining -= 1 + count($rows);
		}
		return [$batches, $partial];
	}
}
