<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;
use DateTimeInterface;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use Sabre\VObject\Component\VCalendar;

/**
 * The split part of a plan: both series, the cut, the repetition before and after, the identities the new series takes
 * over and both invitation forecasts. The forecasts list who would be written to, never an ICS, and are never a proof
 * of delivery.
 */
final class SeriesSplitPlan {
	/** Static presentation only. */
	private function __construct() {}

	/**
	 * @param PreparedCalendarWrite $prepared Any prepared Calendar write.
	 * @param bool $imipEnabled Whether the server sends email invitations.
	 * @return array<string, mixed> `split` for a prepared split, nothing for any other write.
	 */
	public static function extend(PreparedCalendarWrite $prepared, bool $imipEnabled): array {
		$split = $prepared->split;
		if ($split === null || $prepared->before === null || $prepared->after === null) { return []; }
		$new = self::master($split->series);
		$timing = (new EventBuilder())->timing($new);
		$format = $timing['allDay'] ? 'Y-m-d' : DateTimeInterface::ATOM;
		return ['split' => [
			'from' => $split->cut->value(),
			'oldSeries' => ['uid' => (string)$prepared->before->master()?->UID, 'uri' => $prepared->before->uri, 'etag' => $prepared->before->etag,
				'repetitionBefore' => self::rule($prepared->before->vcalendar), 'repetitionAfter' => self::rule($prepared->after)],
			'newSeries' => ['uid' => $split->uid, 'uri' => $split->uri, 'uidReserved' => false, 'summary' => VisibleText::markControls((string)$new->SUMMARY),
				'location' => VisibleText::markControls((string)$new->LOCATION),
				'description' => VisibleText::markControls((string)$new->DESCRIPTION, multiline: true), 'attendees' => self::attendees($new),
				'start' => $timing['start']->format($format), 'end' => $timing['end']->format($format), 'allDay' => $timing['allDay'],
				'timeZone' => $timing['timeZone']?->getName(), 'repetition' => self::rule($split->series)],
			'migrated' => $split->migrated,
			'invitations' => ['newSeries' => $split->newSeriesMessages, 'oldSeries' => $split->oldSeriesMessages, 'delivered' => false,
				'requested' => $split->notify, 'imipEnabled' => $imipEnabled,
				'note' => match (true) {
					!$split->notify => SeriesSplitMessages::forecastSuppressed(),
					$imipEnabled => SeriesSplitMessages::forecastNote(),
					default => SeriesSplitMessages::forecastLocal(),
				}],
			'writes' => SeriesSplitMessages::twoWrites(),
		]];
	}

	/** @param \Sabre\VObject\Component\VEvent $master Master of the new series. @return list<string> Its guests, lower case, sorted. */
	private static function attendees(\Sabre\VObject\Component\VEvent $master): array {
		$out = array_values(array_unique(array_map(static fn ($attendee): string => strtolower((string)$attendee), $master->select('ATTENDEE'))));
		sort($out);
		return $out;
	}

	/** @param VCalendar $calendar Object. @return string|null Its RRULE value, or null for a list of dates. */
	private static function rule(VCalendar $calendar): ?string {
		$rule = self::master($calendar)->RRULE;
		return $rule === null ? null : $rule->getValue();
	}

	/** @param VCalendar $calendar Object. @return \Sabre\VObject\Component\VEvent Its master. */
	private static function master(VCalendar $calendar): \Sabre\VObject\Component\VEvent {
		return (new StoredEvent(0, '', '', $calendar))->master() ?? throw new \LogicException('A prepared split always has a master');
	}
}
