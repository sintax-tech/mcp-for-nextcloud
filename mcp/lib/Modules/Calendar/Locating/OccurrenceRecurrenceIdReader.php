<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use RuntimeException;
use Throwable;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime;

/** Reads native original RID, preserving DATE type and using the native timezone resolver for DATE-TIME. */
final class OccurrenceRecurrenceIdReader {
	/**
	 * @param VEvent $event native override or occurrence object returned by Sabre's iterator
	 * @param DateTimeZone $calendarZone native collection timezone for floating values
	 * @return OccurrenceRecurrenceId original typed identity without mutating the source component
	 * @throws RuntimeException when the native event has no unambiguous temporal identity
	 */
	public function fromEvent(VEvent $event, DateTimeZone $calendarZone): OccurrenceRecurrenceId {
		try {
			$property = $event->{'RECURRENCE-ID'} ?? $event->DTSTART;
			if (!$property instanceof DateTime) throw new RuntimeException();
			if (!$property->hasTime()) return OccurrenceRecurrenceId::date($property->getValue());
			return OccurrenceRecurrenceId::instant(DateTimeImmutable::createFromInterface($property->getDateTime($calendarZone)));
		} catch (Throwable) {
			// Native parser messages may contain the literal RID. Never propagate them or their exception chain.
			throw new RuntimeException('Occurrence identity unavailable');
		}
	}
}
