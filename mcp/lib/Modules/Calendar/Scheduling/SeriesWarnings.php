<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Approval\SeriesSplitContext;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;

/**
 * The plan warnings of a new recurring series, or of a change of the dates or guests of a whole one: the collision and free/busy checks of {@see PlanWarnings} run on each of
 * the first occurrences Sabre expands, with their own start, end and zone and never on an excluded one; each warning that
 * depends on the time names its occurrence, and the warnings are merged once each. The plan says how many occurrences
 * were checked. Any other write keeps the warnings it had.
 */
final class SeriesWarnings {
	/** Warning types that do not depend on the time of an occurrence, so they are not prefixed with it. */
	private const TIMELESS = ['calendarNotShared'];
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param PlanWarnings $warnings the published warnings of one event
	 * @param string $tool registered write tool name
	 * @param PreparedCalendarWrite $prepared proposed write
	 * @param array<string, mixed> $arguments tool arguments, as validated
	 * @param string $userId acting user
	 * @return array{warnings: list<array{type:string, message:string}>, sharedCalendars: list<array{path:string, name:string, owner?:string}>, suggestedCalendar: array{path:string, name:string}|null} the warnings of the plan
	 */
	public static function forWrite(PlanWarnings $warnings, string $tool, PreparedCalendarWrite $prepared, array $arguments, string $userId): array {
		$master = RecurrencePlan::master($prepared->after);
		$split = $prepared->split;
		// A split always creates its new series, so it is sampled even when its times and guests stay as they were.
		if (($split === null && !RecurrencePlan::isSeriesWrite($tool, $prepared, $arguments)) || !$master instanceof VEvent || (!isset($master->RRULE) && !isset($master->RDATE))) {
			return $warnings->forWrite($tool, $prepared, $arguments, $userId);
		}
		$policy = $prepared->before?->policy ?? $warnings->policySnapshot();
		$samples = new SeriesSample();
		$sample = $samples->firstEvents($prepared->after, (string)$master->UID);
		$previous = $split === null ? self::previous($samples, $prepared, $master, $sample['ids']) : self::previousSplit($samples, $prepared, $split, $master, $sample['ids']);
		$merged = ['warnings' => [], 'sharedCalendars' => [], 'suggestedCalendar' => null];
		$seen = [];
		foreach ($sample['events'] as $index => $occurrence) {
			$single = new VCalendar(['PRODID' => EventBuilder::PRODID]);
			$single->add($occurrence);
			$one = $warnings->forWrite($tool, new PreparedCalendarWrite($prepared->source, $prepared->target, $previous[$index] ?? null, $single,
				static fn (): array => throw new RuntimeException('An occurrence checked for warnings is never written'), null, $split, $prepared->externalGuests), $arguments, $userId, $policy);
			$when = $occurrence->DTSTART->getDateTime()->format($occurrence->DTSTART->hasTime() ? 'Y-m-d H:i' : 'Y-m-d');
			foreach ($one['warnings'] as $warning) {
				if (!in_array($warning['type'], self::TIMELESS, true)) {
					$warning['message'] = RecurrenceMessages::onOccurrence($when, $warning['message']);
				}
				$key = $warning['type'] . "\n" . $warning['message'];
				if (!isset($seen[$key])) {
					$seen[$key] = true;
					$merged['warnings'][] = $warning;
				}
			}
			if ($index === 0) {
				$merged['sharedCalendars'] = $one['sharedCalendars'];
				$merged['suggestedCalendar'] = $one['suggestedCalendar'];
			}
		}
		$merged['warnings'][] = ['type' => 'recurrence_warning_scope', 'message' => RecurrenceMessages::warningScope(count($sample['events']), $sample['more'])];
		return $merged;
	}

	/**
	 * The stored occurrence each sample replaces, so the checks of one occurrence leave out its own current slot and
	 * guests and never report the series itself: matched by original instant while the start of the series stays, by
	 * position when it moves. A sample without a stored counterpart gets the stored object with no event, which keeps
	 * the series out of its collisions and gives it no slot of its own.
	 *
	 * @param SeriesSample $samples Sabre's reading of the series
	 * @param PreparedCalendarWrite $prepared proposed write
	 * @param VEvent $master master after the change
	 * @param list<int> $ids original instants of the samples, in order
	 * @return array<int, StoredEvent> the stored counterpart of each sample by its position; empty for a new series
	 */
	private static function previous(SeriesSample $samples, PreparedCalendarWrite $prepared, VEvent $master, array $ids): array {
		$before = $prepared->before;
		$stored = $before?->master();
		if ($before === null || $stored === null) {
			return [];
		}
		$uid = (string)$stored->UID;
		$stays = $stored->DTSTART->getDateTime()->getTimestamp() === $master->DTSTART->getDateTime()->getTimestamp();
		$found = $stays ? $samples->eventsAt($before->vcalendar, $uid, $ids) : $samples->firstEvents($before->vcalendar, $uid)['events'];
		$out = [];
		foreach ($ids as $index => $id) {
			$out[$index] = self::holding($before, $stays ? ($found[$id] ?? null) : ($found[$index] ?? null));
		}
		return $out;
	}

	/**
	 * The stored occurrence of the same original identity as each sample of a split's new series: the series keeps the
	 * identities it took over, so they are matched by original instant; when the requested changes moved its start, by
	 * position within the series as it was taken over, never within the whole stored one.
	 *
	 * @param SeriesSample $samples Sabre's reading of the series
	 * @param PreparedCalendarWrite $prepared the new series against the stored one
	 * @param SeriesSplitContext $split the split being planned
	 * @param VEvent $master master of the new series after the change
	 * @param list<int> $ids original instants of the samples, in order
	 * @return array<int, StoredEvent> the stored counterpart of each sample by its position
	 */
	private static function previousSplit(SeriesSample $samples, PreparedCalendarWrite $prepared, SeriesSplitContext $split, VEvent $master, array $ids): array {
		$before = $prepared->before;
		$stored = $before?->master();
		$taken = (new StoredEvent(0, '', '', $split->migratedSeries))->master();
		if ($before === null || $stored === null || $taken === null) {
			return [];
		}
		$stays = $taken->DTSTART->getDateTime()->getTimestamp() === $master->DTSTART->getDateTime()->getTimestamp();
		$lookup = $stays ? $ids : $samples->firstEvents($split->migratedSeries, $split->uid)['ids'];
		$found = $samples->eventsAt($before->vcalendar, (string)$stored->UID, array_values($lookup));
		$out = [];
		foreach ($ids as $index => $id) {
			$out[$index] = self::holding($before, isset($lookup[$index]) ? ($found[$lookup[$index]] ?? null) : null);
		}
		return $out;
	}

	/**
	 * @param StoredEvent $before stored object
	 * @param VEvent|null $event its occurrence matching a sample, if any
	 * @return StoredEvent the stored object's identity holding only that occurrence, or no event at all
	 */
	private static function holding(StoredEvent $before, ?VEvent $event): StoredEvent {
		$calendar = new VCalendar(['PRODID' => EventBuilder::PRODID]);
		if ($event !== null) {
			$calendar->add($event);
		}
		return new StoredEvent($before->id, $before->uri, $before->etag, $calendar, $before->policy);
	}
}
