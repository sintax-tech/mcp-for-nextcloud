<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;

/**
 * The rule parts Sabre's RRuleIterator honors for each frequency, in the vobject 4.5.6 that server 34.0.4 and 35.0.1
 * ship; a part it ignores would make the stored series differ from the rule, so it is refused instead of written:
 * - DAILY honors BYDAY, and BYMONTH together with BYDAY; it ignores BYMONTHDAY, and BYMONTH alone (nextDaily()).
 * - WEEKLY honors BYDAY only (nextWeekly()).
 * - MONTHLY honors BYDAY, BYMONTHDAY and both together, and ignores BYMONTH (nextMonthly()).
 * - YEARLY honors BYMONTH, and BYDAY or BYMONTHDAY inside those months; without BYMONTH it only adds years (nextYearly()).
 *   With BYMONTH alone it sets the start day in every month and rolls over (31 January → 3 March), which
 *   {@see RecurrenceInput} avoids by writing that day as an explicit BYMONTHDAY.
 */
final class RecurrenceSupport {
	/**
	 * @param string $frequency DAILY, WEEKLY, MONTHLY or YEARLY
	 * @param list<string> $byDay weekday entries
	 * @param list<int> $byMonthDay days of the month
	 * @param list<int> $byMonth months
	 * @return void nothing when Sabre honors every part given
	 * @throws CalendarArgumentException naming the first part Sabre would ignore
	 */
	public function assert(string $frequency, array $byDay, array $byMonthDay, array $byMonth): void {
		$ignored = match ($frequency) {
			'DAILY' => $byMonthDay !== [] ? 'byMonthDay' : ($byMonth !== [] && $byDay === [] ? 'byMonth' : null),
			'WEEKLY', 'MONTHLY' => $byMonth !== [] ? 'byMonth' : null,
			default => null,
		};
		if ($ignored !== null) {
			throw $this->invalid(RecurrenceMessages::notHonored($ignored, $frequency), 'recurrence.' . $ignored);
		}
		if ($frequency === 'YEARLY' && $byMonth === [] && ($byDay !== [] || $byMonthDay !== [])) {
			$field = $byDay !== [] ? 'byDay' : 'byMonthDay';
			throw $this->invalid(RecurrenceMessages::yearlyNeedsMonth($field), 'recurrence.' . $field);
		}
	}

	/**
	 * @param string $message translated reason
	 * @param string $field argument path
	 * @return CalendarArgumentException the refusal, answered with JSON-RPC -32602
	 */
	private function invalid(string $message, string $field): CalendarArgumentException {
		return new CalendarArgumentException($message, $field, $message);
	}
}
