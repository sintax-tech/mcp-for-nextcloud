<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

use DateTimeImmutable;
use DateTimeZone;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Modules\Calendar\Locating\Classification;

/**
 * Converts one event occurrence into the output item returned by the calendar tools.
 */
final class EventMapper {
	/** Summary shown for CONFIDENTIAL events of other owners. */
	public const BUSY_SUMMARY = 'Ocupado';

	/**
	 * @param VEvent $event occurrence (master or override)
	 * @param DateTimeImmutable $start occurrence start
	 * @param DateTimeImmutable $end occurrence end (exclusive)
	 * @param Calendar $calendar calendar holding the event
	 * @param string $visibility Classification::FULL or Classification::BUSY
	 * @param VEvent|null $source Visible stored master, supplied by listing before Sabre removes recurrence properties.
	 * @return array<string, mixed> Published event fields, with recurrence identity only for a FULL-visible series and master.
	 */
	public function toItem(VEvent $event, DateTimeImmutable $start, DateTimeImmutable $end, Calendar $calendar, string $visibility, ?VEvent $source = null): array {
		$allDay = $this->isAllDay($event);
		$busy = $visibility === Classification::BUSY;
		$item = [
			'uid' => (string)($event->UID ?? ''),
			'summary' => $busy ? self::BUSY_SUMMARY : VisibleText::markControls((string)($event->SUMMARY ?? '')),
			'start' => $this->format($start, $allDay),
			'end' => $this->format($end, $allDay),
			'location' => $busy ? '' : VisibleText::markControls((string)($event->LOCATION ?? '')),
			'allDay' => $allDay,
			'availability' => \OCA\Mcp\Modules\Calendar\Composing\EventAvailability::read($event),
		];
		$timeZone = $allDay ? null : $this->timeZone($event);
		if ($timeZone !== null) {
			$item['timeZone'] = $timeZone;
		}
		$item['calendar'] = $calendar->path;
		if ($visibility === Classification::FULL && $source !== null && isset($source->RRULE, $source->RDATE)) {
			$item['recurrenceSource'] = 'RRULE+RDATE';
		}
		return $item + ($visibility === Classification::FULL ? OccurrenceIdentity::fields($event, $source) : []);
	}

	/**
	 * @param VEvent $event event with DTSTART
	 * @return bool whether DTSTART is a DATE value
	 */
	public function isAllDay(VEvent $event): bool {
		$start = $event->DTSTART;
		return $start instanceof DateTimeProperty && !$start->hasTime();
	}

	/**
	 * @param VEvent $event event with DTSTART
	 * @return string|null TZID of DTSTART, when present
	 */
	public function timeZone(VEvent $event): ?string {
		$tzid = $event->DTSTART['TZID'] ?? null;
		return $tzid === null ? null : (string)$tzid;
	}

	/**
	 * @param DateTimeImmutable $date instant or civil day
	 * @param bool $allDay whether to print only the civil day
	 * @return string "YYYY-MM-DD" or UTC ISO with milliseconds, like JavaScript toISOString()
	 */
	private function format(DateTimeImmutable $date, bool $allDay): string {
		return $allDay ? $date->format('Y-m-d') : $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
	}
}
