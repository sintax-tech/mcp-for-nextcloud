<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Creation;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceRule;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarSchema;
use Sabre\VObject\Component\VCalendar;

/**
 * The repetition of a new event in calendar_create_event. Without `recurrence` nothing changes: the event stays a single
 * one, exactly as published. With it, the new grant calendar.recurrence (denied by default, in every upgrade, group
 * and level) is first admitted by the registry from the presence of the argument ({@see ArgumentGrants}); it is
 * checked again here, before any recurrence field is read, on the plan and on the confirmed call, so a grant revoked
 * in between refuses the write with the same text. The repetition is then validated, written on the master VEVENT and read back
 * through Sabre before the PUT.
 */
final class RecurringSeries {
	/** Grant operation a recurring series needs, besides `create`. */
	public const OPERATION = 'recurrence';

	/**
	 * @param GrantPolicy $grants the MCP policy
	 * @param RecurrenceInput $input validation of the `recurrence` argument
	 * @param RecurrenceWriter $writer RRULE, RDATE and EXDATE on the master VEVENT
	 * @param SeriesSample $samples Sabre's reading of the series
	 */
	public function __construct(
		private GrantPolicy $grants,
		private RecurrenceInput $input,
		private RecurrenceWriter $writer,
		private SeriesSample $samples,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated user
	 * @param VCalendar $vcalendar the new event, DTSTART already written
	 * @param EventTiming $timing timing of the first occurrence
	 * @return RecurrenceRule|null the repetition written, or null when the event is a single one
	 * @throws CalendarException when calendar.recurrence is not granted, or checking exceeds the expansion ceiling
	 * @throws CalendarArgumentException when the repetition is invalid or leaves no occurrence
	 * @throws PolicyUnavailable when the grant cannot be resolved now, which never reads as an allow
	 */
	public function apply(array $arguments, string $userId, VCalendar $vcalendar, EventTiming $timing): ?RecurrenceRule {
		if (!array_key_exists('recurrence', $arguments)) {
			return null;
		}
		if (!$this->grants->granted($userId, CalendarSchema::MODULE, self::OPERATION)) {
			throw CalendarException::blocked(ArgumentGrants::message('recurrence', CalendarSchema::MODULE . '.' . self::OPERATION));
		}
		$rule = $this->input->parse((array)$arguments['recurrence'], $timing);
		$this->writer->apply($vcalendar->VEVENT, $rule, $timing);
		$this->samples->verify($vcalendar, (string)$vcalendar->VEVENT->UID, $rule);
		return $rule;
	}
}
