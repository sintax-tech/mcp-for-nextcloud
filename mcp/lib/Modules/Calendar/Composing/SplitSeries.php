<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use Sabre\VObject\Component\VCalendar;

/** The two documents of a split, both request-local and detached from the stored object. */
final class SplitSeries {
	/**
	 * @param VCalendar $old The stored object with its repetition ending before the cut.
	 * @param VCalendar $new The new object, from the cut on, under the new UID.
	 * @param string $uid UID of the new series, generated for this preparation only.
	 * @param int $exceptions Overrides moved to the new series.
	 * @param int $additionalDates RDATE values moved to the new series.
	 * @param int $exceptDates EXDATE values moved to the new series.
	 */
	public function __construct(
		public readonly VCalendar $old,
		public readonly VCalendar $new,
		public readonly string $uid,
		public readonly int $exceptions,
		public readonly int $additionalDates,
		public readonly int $exceptDates,
	) {}
}
