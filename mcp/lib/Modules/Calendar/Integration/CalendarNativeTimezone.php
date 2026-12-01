<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeZone;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\{Reader, TimeZoneUtil};
use Throwable;

/** Native collection timezone decoding shared by exact GET admission and the normal Calendar resolver. */
final class CalendarNativeTimezone {
	/** Static native metadata decoding only. */
	private function __construct() {}

	/** @param mixed $property Native calendar-timezone property; only genuine absence/null uses native UTC default.
	 * @return DateTimeZone Native resolved zone, never a client's preferred display zone.
	 * @throws PolicyUnavailable Any malformed/unresolvable non-null property, without native literals or previous exceptions.
	 */
	public static function fromProperty(mixed $property): DateTimeZone {
		if ($property === null) { return new DateTimeZone('UTC'); }
		try {
			if (!is_string($property) || $property === '') { throw new PolicyUnavailable(); }
			$calendar = Reader::read($property);
			if (!$calendar instanceof VCalendar || count($calendar->select('VTIMEZONE')) !== 1) { throw new PolicyUnavailable(); }
			return TimeZoneUtil::getTimeZone((string)$calendar->VTIMEZONE->TZID, $calendar, true);
		} catch (Throwable) { throw new PolicyUnavailable('Native calendar timezone unavailable'); }
	}
}
