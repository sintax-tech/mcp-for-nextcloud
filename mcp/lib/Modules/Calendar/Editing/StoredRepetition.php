<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property\ICalendar\DateTime;

/**
 * The repetition stored on a series master, read back in the shape of the `recurrence` argument, so a change of the
 * series timing is validated and written by the same {@see RecurrenceInput} as a new series. A repetition this app
 * cannot write back faithfully (several RRULE or RDATE properties, RRULE with RDATE, PERIOD dates or a rule part other
 * than FREQ, INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY, BYMONTH and the default WKST=MO) is not read: null.
 */
final class StoredRepetition {
	/** RRULE parts the `recurrence` argument expresses. */
	private const PARTS = ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'WKST'];

	/**
	 * @param VEvent $master series master as stored
	 * @param bool $allDay whether its dates are days
	 * @return array<string, mixed>|null the repetition as a `recurrence` argument, or null when it cannot be written back
	 */
	public function read(VEvent $master, bool $allDay): ?array {
		$rules = $master->select('RRULE');
		$extra = $master->select('RDATE');
		if (count($rules) > 1 || count($extra) > 1 || ($rules !== [] && $extra !== [])) {
			return null;
		}
		$recurrence = [];
		if ($rules !== []) {
			$parts = array_change_key_case($rules[0]->getParts(), CASE_UPPER);
			if (array_diff(array_keys($parts), self::PARTS) !== [] || strtoupper((string)($parts['WKST'] ?? 'MO')) !== 'MO'
				|| !in_array(strtoupper((string)($parts['FREQ'] ?? '')), RecurrenceInput::FREQUENCIES, true)) {
				return null;
			}
			$recurrence['frequency'] = strtoupper((string)$parts['FREQ']);
			foreach (['INTERVAL' => 'interval', 'COUNT' => 'count'] as $part => $key) {
				if (isset($parts[$part])) {
					$recurrence[$key] = (int)$parts[$part];
				}
			}
			if (isset($parts['UNTIL'])) {
				$recurrence['until'] = $this->format(DateTimeImmutable::createFromInterface(DateTimeParser::parse((string)$parts['UNTIL'], new DateTimeZone('UTC'))), $allDay);
			}
			foreach (['BYDAY' => 'byDay', 'BYMONTHDAY' => 'byMonthDay', 'BYMONTH' => 'byMonth'] as $part => $key) {
				if (isset($parts[$part])) {
					$values = (array)$parts[$part];
					$recurrence[$key] = $part === 'BYDAY' ? array_map('strval', $values) : array_map('intval', $values);
				}
			}
		} elseif ($extra !== []) {
			$dates = $this->dates([$extra[0]], $allDay);
			if ($dates === null) {
				return null;
			}
			$recurrence['dates'] = $dates;
		}
		$except = $this->exceptDates($master, $allDay);
		return $except === null ? null : $recurrence + ($except === [] ? [] : ['exceptDates' => $except]);
	}

	/**
	 * @param VEvent $master series master as stored
	 * @param bool $allDay whether its dates are days
	 * @return list<string>|null every EXDATE in the format of the `recurrence` argument, or null when one is not a date
	 */
	public function exceptDates(VEvent $master, bool $allDay): ?array {
		return $this->dates($master->select('EXDATE'), $allDay);
	}

	/**
	 * @param array<int, mixed> $properties RDATE or EXDATE properties
	 * @param bool $allDay whether to write days
	 * @return list<string>|null their dates, or null when one is not a date or date-time list
	 */
	private function dates(array $properties, bool $allDay): ?array {
		$out = [];
		foreach ($properties as $property) {
			if (!$property instanceof DateTime) {
				return null;
			}
			foreach ($property->getDateTimes(new DateTimeZone('UTC')) as $date) {
				$out[] = $this->format(DateTimeImmutable::createFromInterface($date), $allDay);
			}
		}
		return $out;
	}

	/**
	 * @param DateTimeImmutable $date instant, or civil day
	 * @param bool $allDay whether to write only the day
	 * @return string YYYY-MM-DD, or ISO 8601 in UTC
	 */
	private function format(DateTimeImmutable $date, bool $allDay): string {
		return $allDay ? $date->format('Y-m-d') : $date->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
	}
}
