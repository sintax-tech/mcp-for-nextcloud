<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Composing\IntendedRange;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitMessages;
use OCA\Mcp\Modules\Calendar\Writing\IndexedRange;
use Sabre\VObject\Component\VCalendar;

/**
 * A side of a split is stored only when the range the running server would index holds every one of its live
 * occurrences: NC34 leaves explicit dates of a component without RRULE out, NC35 lets the end of a rule hide a later
 * explicit date and starts at DTSTART, and an occurrence outside the stored range is missing from every time-range search.
 */
final class SplitIndexCoverage {
	/** @param IndexedRange $index Range of the running server. @param IntendedRange $intended Range the series really occupies. */
	public function __construct(private IndexedRange $index, private IntendedRange $intended = new IntendedRange()) {}

	/**
	 * @param VCalendar $document One prepared side of the split.
	 * @return void Its native range holds every live occurrence.
	 * @throws CalendarException When it does not, or when either range cannot be read.
	 */
	public function assertCovered(VCalendar $document): void {
		$wanted = $this->intended->of($document);
		if ($wanted === null) { return; }
		$range = $this->index->range($document->serialize());
		if ($range['first'] > $wanted['first'] || $range['last'] < $wanted['last']) {
			throw CalendarException::blocked(SeriesSplitMessages::unindexable());
		}
	}
}
