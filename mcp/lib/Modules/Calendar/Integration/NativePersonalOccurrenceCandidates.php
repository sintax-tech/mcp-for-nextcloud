<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventSelection, PersonalEventSource, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use Sabre\VObject\Property\ICalendar\DateTime;
use Throwable;

/** Owner-only pages from one exact native object; the shared Sabre loop performs pagination before materialization. */
final class NativePersonalOccurrenceCandidates implements PersonalOccurrenceCandidates {
	/** @param PersonalEventSource $source Fresh session/ACL/CLASS/UID reader, without MCP policy filters.
	 * @param EventExpander $expander Single native recurrence loop and bounded page operation.
	 * @param OccurrenceRecurrenceIdReader $ids Original typed RID reader.
	 * @param NativePersonalOccurrenceDescriptions $descriptions Exact pointer/RID labels for the owner's own marks.
	 */
	public function __construct(private PersonalEventSource $source, private EventExpander $expander,
		private OccurrenceRecurrenceIdReader $ids, private NativePersonalOccurrenceDescriptions $descriptions) {}

	/** {@inheritDoc} */
	public function page(string $actorId, PersonalEventSelection $selection): array {
		try {
			$snapshot = $this->source->read($actorId, $selection);
			$calendar = clone $snapshot->calendar;
			try {
				$events = $calendar->select('VEVENT');
				if ($events === []) throw new PolicyUnavailable();
				foreach ($events as $event) {
					if ((string)($event->UID ?? '') !== $selection->uid) throw new InvalidArgumentException();
				}
				$query = $selection->query;
				$page = $this->expander->page($calendar, $query->from, $query->to, $query->offset(), $query->pageSize, $snapshot->timezone);
				$items = [];
				foreach ($page['items'] as $occurrence) {
					$event = $occurrence['event'];
					if (!$event->DTSTART instanceof DateTime) throw new PolicyUnavailable();
					$allDay = !$event->DTSTART->hasTime();
					$items[] = ['selection' => new PersonalOccurrenceSelection($selection, $this->ids->fromEvent($event, $snapshot->timezone)),
						'title' => (string)($event->SUMMARY ?? ''), 'start' => $occurrence['start']->format($allDay ? 'Y-m-d' : 'c'),
						'end' => $occurrence['end']->format($allDay ? 'Y-m-d' : 'c'), 'allDay' => $allDay];
				}
				return ['items' => $items, 'page' => $query->page, 'pageSize' => $query->pageSize, 'hasMore' => $page['hasMore']];
			} finally { $calendar->destroy(); }
		} catch (FloatingTimezoneUnavailable) {
			return ['items' => [], 'page' => $selection->query->page, 'pageSize' => $selection->query->pageSize, 'hasMore' => false];
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Occurrence selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native occurrence candidates unavailable'); }
	}

	/** {@inheritDoc} */
	public function describe(string $actorId, array $marks): array {
		return $this->descriptions->describe($actorId, $marks);
	}
}
