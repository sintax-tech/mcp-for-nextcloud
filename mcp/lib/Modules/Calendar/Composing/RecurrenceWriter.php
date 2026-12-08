<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeImmutable;
use DateTimeZone;
use Sabre\VObject\Component\VEvent;

/**
 * Writes a {@see RecurrenceRule} on the master VEVENT of a new series, as RFC 5545 asks and as Sabre reads it back:
 * one RRULE, or one RDATE property holding every extra date (Sabre reads only the first RDATE), and one EXDATE. RDATE
 * and EXDATE carry the value type and the zone of DTSTART: VALUE=DATE for an all-day event, else the TZID of the event
 * or UTC, as {@see EventBuilder::setTiming()} writes DTSTART.
 */
final class RecurrenceWriter {
	/**
	 * @param VEvent $event master VEVENT with DTSTART already set; replaced RRULE, RDATE and EXDATE are removed first
	 * @param RecurrenceRule $rule validated repetition
	 * @param EventTiming $timing timing DTSTART was written from
	 * @return void the event is changed in place
	 */
	public function apply(VEvent $event, RecurrenceRule $rule, EventTiming $timing): void {
		unset($event->RRULE, $event->RDATE, $event->EXDATE);
		$rrule = $rule->rrule($timing->allDay);
		if ($rrule !== null) {
			$event->add('RRULE', $rrule);
		}
		$this->dates($event, 'RDATE', $rule->dates, $timing);
		$this->dates($event, 'EXDATE', $rule->exceptDates, $timing);
	}

	/**
	 * @param VEvent $event event to change
	 * @param string $name RDATE or EXDATE
	 * @param list<DateTimeImmutable> $dates dates in UTC, or civil days at UTC midnight
	 * @param EventTiming $timing timing of DTSTART
	 * @return void one property with every date, or nothing for an empty list
	 */
	private function dates(VEvent $event, string $name, array $dates, EventTiming $timing): void {
		if ($dates === []) {
			return;
		}
		if ($timing->allDay) {
			$event->add($name, $dates, ['VALUE' => 'DATE']);
			return;
		}
		$zone = $timing->timeZone ?? new DateTimeZone('UTC');
		$event->add($name, array_map(static fn (DateTimeImmutable $date): DateTimeImmutable => $date->setTimezone($zone), $dates));
	}
}
