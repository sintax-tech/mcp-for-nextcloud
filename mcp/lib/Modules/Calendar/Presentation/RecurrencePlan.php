<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime;

/**
 * The repetition of a new or changed series in its plan and in its receipt: the rule or the extra dates, the excluded
 * dates and only the first occurrences, as Sabre expands them, never the whole series; for a change also the repetition
 * before it and the changed occurrences kept. Nothing is added for a single event or a change that keeps the series.
 */
final class RecurrencePlan {
	/** Static helpers only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $name published write name
	 * @param PreparedCalendarWrite $prepared in-memory draft, repetition already written
	 * @param array<string, mixed> $arguments validated input
	 * @return array<string, mixed> the whole-series effect and the recurrence details where needed
	 */
	public static function extend(string $name, PreparedCalendarWrite $prepared, array $arguments): array {
		$wholeSeries = $name === 'calendar_update_event' && $prepared->occurrence === null && $prepared->split === null
			&& ($prepared->before?->recurring() ?? false);
		$scope = $wholeSeries ? ['seriesScope' => 'whole'] : [];
		$event = self::master($prepared->after);
		if (!self::isSeriesWrite($name, $prepared, $arguments) || !$event instanceof VEvent) {
			return $scope;
		}
		$first = (new SeriesSample())->first($prepared->after, (string)$event->UID);
		$allDay = !$event->DTSTART->hasTime();
		$previous = $prepared->before?->master();
		return $scope + ['recurrence' => self::stored($event) + [
			'first' => array_map(static fn (DateTimeImmutable $start): string => self::format($start, $allDay), $first['starts']),
			'more' => $first['more'],
			'storedInUtc' => !$allDay && !isset($event->DTSTART['TZID']),
			'previous' => $previous instanceof VEvent && (isset($previous->RRULE) || isset($previous->RDATE)) ? self::stored($previous) : null,
			'changedOccurrences' => count(array_filter($prepared->after->select('VEVENT'), static fn (VEvent $e): bool => isset($e->{'RECURRENCE-ID'}))),
			'guestsChanged' => $name === 'calendar_update_event' && array_key_exists('attendees', $arguments),
		]];
	}

	/**
	 * @param string $name published write name
	 * @param PreparedCalendarWrite $prepared in-memory draft
	 * @param array<string, mixed> $arguments validated input
	 * @return bool whether the write creates a series or changes a whole one: a new event with `recurrence`, or an update
	 *              with `recurrence` or with new dates or guests of a stored series
	 */
	public static function isSeriesWrite(string $name, PreparedCalendarWrite $prepared, array $arguments): bool {
		// A split shows its own two series (SeriesSplitPlan); its arguments change the new series, never the stored one.
		if ($prepared->occurrence !== null || $prepared->split !== null) { return false; }
		if ($name !== 'calendar_create_event' && $name !== 'calendar_update_event') {
			return false;
		}
		if (array_key_exists('recurrence', $arguments)) {
			return true;
		}
		return $name === 'calendar_update_event' && ($prepared->before?->recurring() ?? false)
			&& array_intersect_key($arguments, array_flip(['start', 'end', 'allDay', 'timeZone', 'attendees'])) !== [];
	}

	/**
	 * @param array<string, mixed> $plan complete calendar plan
	 * @return list<string> translated lines, or none for a single event
	 */
	public static function lines(array $plan): array {
		$series = $plan['recurrence'] ?? null;
		if (!is_array($series)) {
			return [];
		}
		$lines = [$series['rule'] !== null
			? Translator::t('- Repeats: %s', [PlanText::inline((string)$series['rule'], 200)])
			: Translator::t('- Repeats on these extra dates: %s', [self::listing($series['dates'])])];
		if ($series['exceptDates'] !== []) {
			$lines[] = Translator::t('- Left out: %s', [self::listing($series['exceptDates'])]);
		}
		$lines[] = Translator::t('- First occurrences: %s', [self::listing($series['first']) . ($series['more'] ? ' …' : '')]);
		if ($series['ends'] === false) {
			$lines[] = Translator::t('- Ends: never');
		}
		$previous = $series['previous'] ?? null;
		if (is_array($previous) && [$previous['rule'], $previous['dates'], $previous['exceptDates']] !== [$series['rule'], $series['dates'], $series['exceptDates']]) {
			$lines[] = Translator::t('- Repetition before the change: %s', [PlanText::inline((string)($previous['rule'] ?? implode(', ', $previous['dates'])), 200)]);
		}
		if (($series['changedOccurrences'] ?? 0) > 0) {
			$lines[] = Translator::t('- Changed occurrences kept: %s', [$series['changedOccurrences']]);
		}
		return $lines;
	}

	/**
	 * @param array<string, mixed> $plan fully assembled plan
	 * @return array<string, mixed> the plan with the warnings of a series, which survive a custom-renderer fallback
	 */
	public static function withWarnings(array $plan): array {
		if (($plan['seriesScope'] ?? null) === 'whole') {
			$plan['warnings'][] = ['type' => 'whole_series', 'message' => Translator::t('This change affects the recurring series.')];
		}
		$series = $plan['recurrence'] ?? null;
		if (!is_array($series)) {
			return $plan;
		}
		if ($series['more'] === true) {
			$plan['warnings'][] = ['type' => 'recurrence_samples', 'message' => RecurrenceMessages::samplesOnly()];
		}
		if ($series['storedInUtc'] === true) {
			$plan['warnings'][] = ['type' => 'recurrence_utc', 'message' => RecurrenceMessages::utcSeries()];
		}
		if (($series['guestsChanged'] ?? false) === true && $series['changedOccurrences'] > 0) {
			$plan['warnings'][] = ['type' => 'recurrence_exception_guests', 'message' => RecurrenceMessages::changedOccurrenceGuests($series['changedOccurrences'])];
		}
		return $plan;
	}

	/**
	 * @param VCalendar $calendar calendar object as the server stored it
	 * @return array<string, mixed> the `recurrence` block of the receipt, read from its master, or nothing for a single event
	 */
	public static function receipt(VCalendar $calendar): array {
		$event = self::master($calendar);
		return $event !== null && (isset($event->RRULE) || isset($event->RDATE)) ? ['recurrence' => self::stored($event)] : [];
	}

	/**
	 * @param VCalendar|null $calendar calendar object
	 * @return VEvent|null its master, the VEVENT without RECURRENCE-ID wherever it is stored, or null
	 */
	public static function master(?VCalendar $calendar): ?VEvent {
		return $calendar === null ? null : (new StoredEvent(0, '', '', $calendar))->master();
	}

	/**
	 * @param VEvent $event master VEVENT already admitted for FULL presentation
	 * @return array{rule: string|null, dates: list<string>, exceptDates: list<string>, ends: bool} what the event repeats by
	 */
	public static function stored(VEvent $event): array {
		$rule = isset($event->RRULE) ? (string)$event->RRULE : null;
		$parts = $rule === null ? [] : $event->RRULE->getParts();
		return ['rule' => $rule, 'dates' => self::dates($event, 'RDATE'), 'exceptDates' => self::dates($event, 'EXDATE'),
			'ends' => $rule === null || isset($parts['COUNT']) || isset($parts['UNTIL'])];
	}

	/**
	 * @param VEvent $event master VEVENT
	 * @param string $name RDATE or EXDATE
	 * @return list<string> every date of every such property, YYYY-MM-DD for days or ISO 8601 in UTC
	 */
	private static function dates(VEvent $event, string $name): array {
		$out = [];
		foreach ($event->select($name) as $property) {
			if ($property instanceof DateTime) {
				foreach ($property->getDateTimes(new DateTimeZone('UTC')) as $date) {
					$out[] = self::format(DateTimeImmutable::createFromInterface($date), !$property->hasTime());
				}
			}
		}
		return $out;
	}

	/**
	 * @param DateTimeImmutable $date instant, or civil day
	 * @param bool $allDay whether to write only the day
	 * @return string YYYY-MM-DD, or ISO 8601 in UTC
	 */
	private static function format(DateTimeImmutable $date, bool $allDay): string {
		return $allDay ? $date->format('Y-m-d') : $date->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
	}

	/**
	 * @param list<string> $dates formatted dates
	 * @return string the dates, comma separated, escaped for the plan
	 */
	private static function listing(array $dates): string {
		return PlanText::inline(implode(', ', $dates), 600);
	}
}
