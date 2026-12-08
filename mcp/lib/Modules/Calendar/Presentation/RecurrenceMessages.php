<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/**
 * English source texts of recurring series, translated for the user. Tool and property descriptions stay English for
 * the model and are not translated.
 */
final class RecurrenceMessages {
	/** Fixed English description of the limitation declared by recurrenceSource in listing imported series. */
	public const IMPORTED_SOURCE_NOTE = 'An item with recurrenceSource RRULE+RDATE comes from an imported series with both a rule and extra dates; Nextcloud uses the start and the extra dates only, ignoring the rule, and the listed items reflect that native expansion.';
	/** Description of the `recurrence` property of calendar_create_event. */
	public const PROPERTY = 'Optional repetition that turns the event into a recurring series; needs the calendar.recurrence permission. Give either frequency (with interval, byDay, byMonthDay, byMonth and at most one of count or until) or dates, never both, because Nextcloud ignores the rule when a series also has extra dates. Dates use the format of start (YYYY-MM-DD for all-day events). Omit it for a single event.';
	/** Description of the `recurrence` property of calendar_update_event. */
	public const UPDATE_PROPERTY = 'Optional new repetition of the whole series, or of a single event that becomes a series; needs the calendar.recurrence permission. Same fields as on create, computed from the updated start. Without exceptDates the excluded dates are kept; with it they are replaced, and [] removes them all. Changed occurrences stay as they are and must still fall on the new dates, otherwise the update is refused.';
	/** Description of `frequency`. */
	public const FREQUENCY = 'How often the series repeats.';
	/** Description of `interval`. */
	public const INTERVAL = 'Repeat every N periods of the frequency, e.g. 2 with WEEKLY for every two weeks. Default 1.';
	/** Description of `count`. */
	public const COUNT = 'Total number of occurrences, the first included. Not with until; omit both for a series without end.';
	/** Description of `until`. */
	public const UNTIL = 'Last day or instant an occurrence may start, inclusive. Not with count.';
	/** Description of `byDay`. */
	public const BY_DAY = 'Weekdays MO, TU, WE, TH, FR, SA, SU; with MONTHLY or YEARLY a position may lead, e.g. 2WE for the second Wednesday or -1FR for the last Friday.';
	/** Description of `byMonthDay`. */
	public const BY_MONTH_DAY = 'Days of the month, 1 to 31 or -1 to -31 counted from the end. Not with WEEKLY.';
	/** Description of `byMonth`. */
	public const BY_MONTH = 'Months, 1 to 12.';
	/** Description of `dates`. */
	public const DATES = 'Explicit extra occurrences after start, instead of a frequency.';
	/** Description of `exceptDates`. */
	public const EXCEPT_DATES = 'Occurrences to leave out; each must be the start of an occurrence of the series.';

	/** Static texts only; never instantiated. */
	private function __construct() {
	}

	/** @return string Clear preflight refusal of a native indexing or significant invitation overflow. */
	public static function nativeCapacityLimit(): string {
		return Translator::t('Nextcloud cannot store this series within its native recurrence expansion limit. Reduce the finite series or add exclusions before confirming.');
	}

	/** @return string Fail-closed refusal when the native read cannot establish admission. */
	public static function nativeCapacityUnavailable(): string {
		return Translator::t('Nextcloud recurrence validation is unavailable. No event was written; try again later.');
	}

	/** @return string localized guide note explaining the native limitation of mixed imported recurrence */
	public static function importedSourceNote(): string {
		return Translator::t('An item with recurrenceSource RRULE+RDATE comes from an imported series with both a rule and extra dates; Nextcloud uses the start and the extra dates only, ignoring the rule, and the listed items reflect that native expansion.');
	}

	/** @return string refusal of a rule and extra dates together */
	public static function ruleAndDates(): string {
		return Translator::t('Give either a frequency or dates for the series, not both: Nextcloud ignores the rule when a series also has extra dates.');
	}

	/** @return string refusal of a recurrence with neither a frequency nor dates */
	public static function nothingRepeats(): string {
		return Translator::t('The recurrence needs a frequency or dates.');
	}

	/** @return string refusal of count and until together */
	public static function countAndUntil(): string {
		return Translator::t('Give count or until for the series, not both.');
	}

	/**
	 * @param string $field recurrence field the parts belong to
	 * @return string refusal of a part that only a frequency can carry
	 */
	public static function needsFrequency(string $field): string {
		return Translator::t('%s needs a frequency.', [$field]);
	}

	/** @return string refusal of an invalid weekday entry */
	public static function invalidDay(): string {
		return Translator::t('byDay takes weekdays MO to SU, optionally led by a position from -53 to 53 other than 0, e.g. 2WE.');
	}

	/** @return string refusal of a position on a weekday outside MONTHLY or YEARLY */
	public static function positionNeedsMonthOrYear(): string {
		return Translator::t('A position on a weekday, such as 2WE, needs the MONTHLY or YEARLY frequency.');
	}

	/** @return string refusal of day 0 of the month */
	public static function invalidMonthDay(): string {
		return Translator::t('byMonthDay takes 1 to 31, or -1 to -31 counted from the end of the month.');
	}

	/** @return string refusal of a day of the month with WEEKLY */
	public static function monthDayWithWeekly(): string {
		return Translator::t('byMonthDay cannot be used with the WEEKLY frequency.');
	}

	/**
	 * @param string $field recurrence field Nextcloud would ignore
	 * @param string $frequency the frequency of the series
	 * @return string refusal of a rule part the native expansion ignores
	 */
	public static function notHonored(string $field, string $frequency): string {
		return Translator::t('Nextcloud ignores %1$s with the %2$s frequency, so the series would not match the rule; leave %1$s out or choose another frequency.', [$field, $frequency]);
	}

	/**
	 * @param string $field byDay or byMonthDay
	 * @return string refusal of a yearly part without months
	 */
	public static function yearlyNeedsMonth(string $field): string {
		return Translator::t('With the YEARLY frequency, Nextcloud honors %s only together with byMonth.', [$field]);
	}

	/** @return string refusal of a start that is not an occurrence of the rule */
	public static function startOffRule(): string {
		return Translator::t('The start must itself be an occurrence of the rule: its weekday, day and month must be among those the rule lists.');
	}

	/** @return string refusal of a repeated entry */
	public static function repeated(): string {
		return Translator::t('Each value may appear only once.');
	}

	/** @return string refusal of an end before the start */
	public static function untilBeforeStart(): string {
		return Translator::t('until must not be before the start of the event.');
	}

	/** @return string refusal of an extra date that is not after the start */
	public static function dateNotAfterStart(): string {
		return Translator::t('Each extra date must be after the start of the event.');
	}

	/** @return string refusal of an excluded date that matches no occurrence */
	public static function exceptDateMissed(): string {
		return Translator::t('Each excluded date must be the start of an occurrence of the series.');
	}

	/** @return string refusal of a series that has no occurrence left */
	public static function noOccurrence(): string {
		return Translator::t('This recurrence produces no occurrence.');
	}

	/** @return string warning of a timed series stored in UTC */
	public static function utcSeries(): string {
		return Translator::t('The series is stored in UTC, so its local time moves when daylight saving time changes; give timeZone to keep the local time.');
	}

	/**
	 * @param int $checked occurrences the conflict and availability checks ran on
	 * @param bool $more whether the series has more occurrences than those
	 * @return string the scope of the conflict and availability warnings of a series
	 */
	public static function warningScope(int $checked, bool $more): string {
		return $more
			? Translator::t('Conflicts and availability were checked only for the first %s occurrences of the series.', [$checked])
			: Translator::t('Conflicts and availability were checked for all %s occurrences of the series.', [$checked]);
	}

	/**
	 * @param string $when local start of the occurrence
	 * @param string $message warning of that occurrence
	 * @return string the warning, naming the occurrence it belongs to
	 */
	public static function onOccurrence(string $when, string $message): string {
		return Translator::t('Occurrence of %1$s: %2$s', [$when, $message]);
	}

	/** @return string refusal of switching a series between all-day and timed */
	public static function seriesAllDay(): string {
		return Translator::t('A recurring series cannot switch between all-day and timed: its excluded and changed occurrences keep their dates. Create a new series instead.');
	}

	/** @return string refusal of a timing change when the stored repetition cannot be written back faithfully */
	public static function unreadableRepetition(): string {
		return Translator::t('The repetition of this series uses parts this app cannot write back unchanged, so its dates cannot be changed here; give the full repetition again or use the Calendar app.');
	}

	/**
	 * @param string $tzid time zone identifier of the series start
	 * @return string refusal of a date change of a series whose zone cannot be resolved
	 */
	public static function seriesZoneUnknown(string $tzid): string {
		return Translator::t('The time zone of this series (%s) is not one Nextcloud can resolve, so its dates cannot be changed here without moving its local times; use the Calendar app.', [$tzid]);
	}

	/** @return string refusal of a change that would leave a changed occurrence off the series */
	public static function changedOccurrencesOff(): string {
		return Translator::t('Some changed occurrences of this series would no longer fall on its new dates; move or remove them first, or keep the dates.');
	}

	/**
	 * @param int $count changed occurrences that keep their own guest list
	 * @return string warning that a guest change of a series reaches its master only
	 */
	public static function changedOccurrenceGuests(int $count): string {
		return Translator::t('The guest list changes on the series; %s changed occurrences keep their own participants.', [$count]);
	}

	/** @return string warning that only the first occurrences of a series are shown */
	public static function samplesOnly(): string {
		return Translator::t('Only the first occurrences of the series are listed; the calendar shows the rest.');
	}
}
