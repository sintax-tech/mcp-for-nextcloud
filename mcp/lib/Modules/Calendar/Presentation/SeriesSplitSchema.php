<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

/** The split remains an optional branch of the existing update tool, with its own cumulative authority. */
final class SeriesSplitSchema {
	/** English schema source; discovery translates the individual source fragments. */
	public const UPDATE = ' With splitFrom, creates a new series from that original occurrence onward and shortens the original series. Needs calendar.edit, calendar.create, calendar.recurrence and calendar.series.split. Only the organizer, or an actor of a series without attendees, may split. The two native writes are not atomic and are never retried or rolled back; partial or uncertain results require review. The new UID shown in a preview is not reserved; confirmation prepares again.';
	/** The cut is an original identity, with the same value type as the series. */
	public const SELECTOR = 'The original start of the first occurrence to move to the new series: YYYY-MM-DD for all-day or an ISO instant with Z/offset for timed series. Use an occurrence after the first one. Do not combine splitFrom with recurrenceId or participationStatus. Needs calendar.edit, calendar.create, calendar.recurrence and calendar.series.split.';

	/** Static schema only. */
	private function __construct() {}

	/** @return array<string, mixed> The bounded optional selector, using the shared Calendar schema builder. */
	public static function selector(): array { return CalendarSchema::text(self::SELECTOR, 1, 64); }
}
