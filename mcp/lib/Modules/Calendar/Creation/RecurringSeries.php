<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Creation;

use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceRule;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use Sabre\VObject\Component\VCalendar;

/**
 * The repetition of a new event in calendar_create_event. Without `recurrence` nothing changes: the event stays a single
 * one, exactly as published. With it, the event becomes a recurring series under calendar.create (since 1.6.0, #74, the
 * former calendar.recurrence grant is folded into the base operations), and the plan shows the repetition and its first
 * occurrences before anything is written. The repetition is validated, written on the master VEVENT and read back
 * through Sabre before the PUT.
 */
final class RecurringSeries {
	/**
	 * @param RecurrenceInput $input validation of the `recurrence` argument
	 * @param RecurrenceWriter $writer RRULE, RDATE and EXDATE on the master VEVENT
	 * @param SeriesSample $samples Sabre's reading of the series
	 */
	public function __construct(
		private RecurrenceInput $input,
		private RecurrenceWriter $writer,
		private SeriesSample $samples,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param VCalendar $vcalendar the new event, DTSTART already written
	 * @param EventTiming $timing timing of the first occurrence
	 * @return RecurrenceRule|null the repetition written, or null when the event is a single one
	 * @throws CalendarException when checking exceeds the expansion ceiling
	 * @throws CalendarArgumentException when the repetition is invalid or leaves no occurrence
	 */
	public function apply(array $arguments, VCalendar $vcalendar, EventTiming $timing): ?RecurrenceRule {
		if (!array_key_exists('recurrence', $arguments)) {
			return null;
		}
		$rule = $this->input->parse((array)$arguments['recurrence'], $timing);
		$this->writer->apply($vcalendar->VEVENT, $rule, $timing);
		$this->samples->verify($vcalendar, (string)$vcalendar->VEVENT->UID, $rule);
		return $rule;
	}
}
