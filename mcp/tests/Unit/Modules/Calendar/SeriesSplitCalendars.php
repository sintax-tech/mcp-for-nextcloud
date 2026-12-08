<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeZone;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Reader;

/** Imported-looking series for the split tests, plus independent readers of the two resulting documents. */
final class SeriesSplitCalendars {
	/** Original start of the third weekly instance, after the Berlin DST transition. */
	public const CUT = '2026-03-30T07:00:00Z';

	/** Static helper only. */
	private function __construct() {}

	/** @return string Weekly Berlin series across DST: an override moved across the cut, one migrated override and one future EXDATE. */
	public static function weekly(): string {
		return self::calendar("UID:split\nDTSTAMP:20260301T000000Z\nSEQUENCE:3\n"
			. "DTSTART;TZID=Europe/Berlin:20260316T090000\nDTEND;TZID=Europe/Berlin:20260316T100000\n"
			. "RRULE:FREQ=WEEKLY;COUNT=6\nEXDATE;TZID=Europe/Berlin:20260406T090000\nSUMMARY:Weekly\n"
			. "X-CLIENT:master-extension\nBEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT15M\nDESCRIPTION:Reminder\nEND:VALARM",
			"BEGIN:VEVENT\nUID:split\nDTSTAMP:20260302T000000Z\nSEQUENCE:5\nRECURRENCE-ID;TZID=Europe/Berlin:20260323T090000\n"
			. "DTSTART:20260331T110000Z\nDTEND:20260331T120000Z\nSUMMARY:Moved across the cut\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:split\nDTSTAMP:20260302T000000Z\nSEQUENCE:9\nRECURRENCE-ID;TZID=Europe/Berlin:20260413T090000\n"
			. "DTSTART:20260329T100000Z\nDTEND:20260329T110000Z\nSUMMARY:Future exception\nX-CLIENT:future-extension\nEND:VEVENT");
	}

	/**
	 * @param string $master Master VEVENT lines without BEGIN/END.
	 * @param string $extra Further complete components of the same object.
	 * @return string Object with a Berlin VTIMEZONE and a calendar-level extension, CRLF terminated.
	 */
	public static function calendar(string $master, string $extra = ''): string {
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//external//EN\nX-WR-CALNAME:Imported\n"
			. "BEGIN:VTIMEZONE\nTZID:Europe/Berlin\nBEGIN:DAYLIGHT\nTZOFFSETFROM:+0100\nTZOFFSETTO:+0200\nTZNAME:CEST\n"
			. "DTSTART:19700329T020000\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\nEND:DAYLIGHT\nBEGIN:STANDARD\nTZOFFSETFROM:+0200\n"
			. "TZOFFSETTO:+0100\nTZNAME:CET\nDTSTART:19701025T030000\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\nEND:STANDARD\nEND:VTIMEZONE\n"
			. "BEGIN:VEVENT\n" . trim($master) . "\nEND:VEVENT\n" . ($extra === '' ? '' : trim($extra) . "\n") . "END:VCALENDAR\n";
		return str_replace("\n", "\r\n", $text);
	}

	/** @param string $data Serialized object. @return VCalendar Independent parse, never the prepared instance. */
	public static function read(string $data): VCalendar {
		$calendar = Reader::read($data);
		if (!$calendar instanceof VCalendar) { throw new \RuntimeException('Not a calendar'); }
		return $calendar;
	}

	/** @param VCalendar $calendar Object. @return VEvent Component without RECURRENCE-ID. */
	public static function master(VCalendar $calendar): VEvent {
		foreach ($calendar->select('VEVENT') as $event) {
			if (!isset($event->{'RECURRENCE-ID'})) { return $event; }
		}
		throw new \RuntimeException('No master');
	}

	/** @param VCalendar $calendar Object. @return list<string> Original identities of the overrides, as UTC instants or civil days. */
	public static function overrides(VCalendar $calendar): array {
		$out = [];
		foreach ($calendar->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if ($rid === null) { continue; }
			// A TZID value is read in its own zone: the instant is converted to UTC, never relabeled.
			$out[] = $rid->hasTime() ? $rid->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : $rid->getDateTime()->format('Y-m-d');
		}
		sort($out);
		return $out;
	}

	/** @param VEvent $event Component. @param string $name RDATE or EXDATE. @return list<string> Every raw value with its own parameters, one per entry. */
	public static function values(VEvent $event, string $name): array {
		$out = [];
		foreach ($event->select($name) as $property) {
			$parameters = [];
			foreach ($property->parameters() as $parameter) { $parameters[] = $parameter->name . '=' . (string)$parameter; }
			sort($parameters);
			foreach ($property->getParts() as $part) { $out[] = implode(';', $parameters) . ':' . (string)$part; }
		}
		sort($out);
		return $out;
	}

	/**
	 * Nominal occurrences of the master read independently of the production partition: DTSTART, every RRULE slot from
	 * Sabre's rule iterator, every RDATE value (a PERIOD by its start), minus every EXDATE value.
	 *
	 * @param VCalendar $calendar Object.
	 * @return list<string> UTC instants or civil days, sorted.
	 */
	public static function instances(VCalendar $calendar): array {
		$master = self::master($calendar);
		$timed = $master->DTSTART->hasTime();
		$utc = new DateTimeZone('UTC');
		$key = static fn (\DateTimeInterface $value): string => $timed
			? \DateTimeImmutable::createFromInterface($value)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z') : $value->format('Y-m-d');
		$found = [$key($master->DTSTART->getDateTime())];
		if (isset($master->RRULE)) {
			$slots = new \Sabre\VObject\Recur\RRuleIterator($master->RRULE->getParts(), $master->DTSTART->getDateTime());
			for ($i = 0; $slots->valid() && $i < 500; ++$i, $slots->next()) { $found[] = $key($slots->current()); }
		}
		foreach ($master->select('RDATE') as $property) {
			if ($property instanceof \Sabre\VObject\Property\ICalendar\Period) {
				foreach ($property->getParts() as $part) { $found[] = $key(\Sabre\VObject\DateTimeParser::parse(explode('/', (string)$part)[0], $utc)); }
				continue;
			}
			foreach ($property->getDateTimes() as $value) { $found[] = $key($value); }
		}
		$excluded = [];
		foreach ($master->select('EXDATE') as $property) {
			foreach ($property->getDateTimes() as $value) { $excluded[] = $key($value); }
		}
		$out = array_values(array_unique(array_diff($found, $excluded)));
		sort($out);
		return $out;
	}

	/** @param VEvent $event Component. @return array<string, string> RRULE parts, case-normalized keys. */
	public static function rule(VEvent $event): array {
		$parts = [];
		foreach ($event->RRULE->getParts() as $key => $value) { $parts[strtoupper((string)$key)] = is_array($value) ? implode(',', $value) : (string)$value; }
		ksort($parts);
		return $parts;
	}
}
