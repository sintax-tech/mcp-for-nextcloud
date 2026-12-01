<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

use Sabre\VObject\Component\{VCalendar, VEvent};

/** The only delivery annotations omitted when comparing a proposed event with native scheduling readback. */
final class SchedulingStatusProjection {
	/** Static projection only. */
	private function __construct() {}

	/** @param VEvent|VCalendar $copy Caller-owned detached event or calendar. @return void Removes only ATTENDEE/ORGANIZER delivery status, leaving participant decisions and every other property intact. */
	public static function strip(VEvent|VCalendar $copy): void {
		$events = $copy instanceof VEvent ? [$copy] : $copy->select('VEVENT');
		foreach ($events as $event) {
			foreach (['ATTENDEE', 'ORGANIZER'] as $name) {
				foreach ($event->select($name) as $property) { unset($property['SCHEDULE-STATUS']); }
			}
		}
	}
}
