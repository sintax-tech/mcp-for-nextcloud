<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

/** The time range the running server would index for one calendar object, which bounds every time-range search of it. */
interface IndexedRange {
	/**
	 * @param string $calendarData Proposed serialized object; never stored here.
	 * @return array{first:int, last:int} The first and last instants the native index would store, as Unix timestamps.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Unavailable when the native index cannot be read.
	 */
	public function range(string $calendarData): array;
}
