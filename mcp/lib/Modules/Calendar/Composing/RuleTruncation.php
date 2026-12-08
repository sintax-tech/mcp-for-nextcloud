<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;

/**
 * The two ends of a split rule. The old RRULE ends strictly before the cut with UNTIL and loses COUNT, never keeping
 * both and never lengthening a rule that already ended earlier; the new RRULE keeps the slots of the original from the
 * cut on: COUNT minus the slots it already used, or the same inclusive UNTIL.
 */
final class RuleTruncation {
	/**
	 * @param VEvent $old Master of the old series, still with its original DTSTART.
	 * @param OccurrenceId $cut Original identity of the cut.
	 * @return void The RRULE, when there is one, ends before the cut.
	 * @throws CalendarException When the stored UNTIL cannot be read.
	 */
	public function end(VEvent $old, OccurrenceId $cut): void {
		if (!isset($old->RRULE)) { return; }
		$start = $old->DTSTART;
		$parts = $old->RRULE->getParts();
		unset($parts['COUNT']);
		if (!$start->hasTime()) {
			$until = $cut->date->modify('-1 day')->format('Ymd');
		} else {
			$floating = !isset($start['TZID']) && !str_ends_with($start->getValue(), 'Z');
			$until = $cut->date->setTimezone(new DateTimeZone('UTC'))->modify('-1 second')->format($floating ? 'Ymd\THis' : 'Ymd\THis\Z');
		}
		if (isset($parts['UNTIL']) && $this->instant((string)$parts['UNTIL'], $start) < $this->instant($until, $start)) {
			$until = (string)$parts['UNTIL'];
		}
		unset($parts['UNTIL']);
		$parts['UNTIL'] = $until;
		$old->RRULE->setParts($parts);
	}

	/**
	 * @param VEvent $new Master of the new series.
	 * @param int $used RRULE slots of the original strictly before the cut, DTSTART included.
	 * @return void COUNT, when there is one, keeps only the slots from the cut on; UNTIL is left as it was.
	 */
	public function remaining(VEvent $new, int $used): void {
		if (!isset($new->RRULE)) { return; }
		$parts = $new->RRULE->getParts();
		if (!isset($parts['COUNT'])) { return; }
		$parts['COUNT'] = (string)max(1, (int)$parts['COUNT'] - $used);
		$new->RRULE->setParts($parts);
	}

	/**
	 * @param string $value UNTIL value.
	 * @param \Sabre\VObject\Property\ICalendar\DateTime $start DTSTART giving the zone of floating values.
	 * @return int Instant of the value.
	 * @throws CalendarException When the value is not a date or date-time.
	 */
	private function instant(string $value, \Sabre\VObject\Property\ICalendar\DateTime $start): int {
		try {
			return DateTimeParser::parse($value, $start->getDateTime(new DateTimeZone('UTC'))->getTimezone())->getTimestamp();
		} catch (\Throwable) {
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
	}
}
