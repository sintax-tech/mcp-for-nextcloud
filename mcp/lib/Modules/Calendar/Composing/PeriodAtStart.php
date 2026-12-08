<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VEvent;

/**
 * An RDATE PERIOD starting at DTSTART names the same occurrence as the start, so it must end exactly when the master's
 * own duration ends that occurrence; otherwise the series would describe two different occurrences of one identity.
 * Checked on every document the split proposes, including after the requested changes.
 */
final class PeriodAtStart {
	/** @param ExplicitDates $dates PERIOD ends, refusing one start with conflicting ends. @param IntendedRange $range End of one occurrence by the master's duration. */
	public function __construct(private ExplicitDates $dates = new ExplicitDates(), private IntendedRange $range = new IntendedRange()) {}

	/**
	 * @param VEvent $master Master of a proposed series.
	 * @return void Any PERIOD at its start ends with the occurrence the start defines.
	 * @throws CalendarException Generic conflict when it does not, or when periods of one start disagree.
	 */
	public function assertSameOccurrence(VEvent $master): void {
		$key = InstanceKey::of($master->DTSTART);
		$end = $this->dates->periodEnds($master)[$key] ?? null;
		if ($end !== null && $end !== $this->range->end($master, IntendedRange::start($key))) {
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
	}
}
