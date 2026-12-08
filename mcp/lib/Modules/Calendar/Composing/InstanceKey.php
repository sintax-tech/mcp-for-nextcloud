<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeInterface;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * The comparable identity of one instance: the civil day of a DATE, or the exact instant of a DATE-TIME. The same rule
 * as {@see \OCA\Mcp\Modules\Calendar\Locating\OccurrenceId::sameIdentity()}, written as a key so sets can be compared.
 */
final class InstanceKey {
	/** Static helper only. */
	private function __construct() {}

	/**
	 * @param DateProperty $property Single-valued DTSTART, RECURRENCE-ID, RDATE or EXDATE, in its own TZID or floating form.
	 * @return string `D` and the civil day for a DATE, `T` and the UTC timestamp for a DATE-TIME.
	 */
	public static function of(DateProperty $property): string {
		return self::instant($property->getDateTime(new DateTimeZone('UTC')), $property->hasTime());
	}

	/**
	 * @param DateTimeInterface $value Instant, or a DATE at midnight of the zone it was read in.
	 * @param bool $hasTime Whether the value is a DATE-TIME.
	 * @return string The key of that instance.
	 */
	public static function instant(DateTimeInterface $value, bool $hasTime): string {
		return $hasTime ? 'T' . $value->getTimestamp() : 'D' . $value->format('Y-m-d');
	}

	/**
	 * @param string $left Key of one instance.
	 * @param string $right Key of another instance of the same series.
	 * @return bool Whether the left instance is strictly earlier.
	 * @throws CalendarException When a DATE is compared with a DATE-TIME, which no series can hold.
	 */
	public static function before(string $left, string $right): bool {
		if ($left[0] !== $right[0]) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		return $left[0] === 'T' ? (int)substr($left, 1) < (int)substr($right, 1) : strcmp($left, $right) < 0;
	}
}
