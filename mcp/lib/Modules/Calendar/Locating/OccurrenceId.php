<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;
use Sabre\VObject\TimeZoneUtil;

/** An original occurrence identity, typed like the series DTSTART and written in its original TZID or floating form. */
final class OccurrenceId {
	/**
	 * @param DateTimeImmutable $date Original instant, or civil DATE at UTC midnight.
	 * @param DateProperty $rid RECURRENCE-ID in the master's original representation.
	 */
	private function __construct(public readonly DateTimeImmutable $date, private DateProperty $rid) {}

	/**
	 * @param string $input Civil DATE or ISO timestamp with Z/offset; never the moved DTSTART of an override.
	 * @param VEvent $master Master of the recurring object.
	 * @param VCalendar $calendar Object supplying any VTIMEZONE definitions.
	 * @param string $field Public argument named by a refusal: recurrenceId, or splitFrom for a split.
	 * @return self Typed identity with a native round-trip preserving the requested instant.
	 * @throws CalendarArgumentException On a mismatched type, fractional instant or ambiguous local representation.
	 * @throws CalendarException On an unreadable series timezone.
	 */
	public static function parse(string $input, VEvent $master, VCalendar $calendar, string $field = 'recurrenceId'): self {
		$start = $master->DTSTART;
		if (!$start instanceof DateProperty) { throw CalendarException::notFound(); }
		$dates = new DateInput();
		if ($start->hasTime() === $dates->isDateOnly($input)) {
			throw new CalendarArgumentException(CalendarMessages::invalidIsoDate($field), $field);
		}
		$date = $start->hasTime() ? $dates->parse($input, $field) : $dates->day($input, $field);
		if ($date->format('u') !== '000000') {
			throw new CalendarArgumentException(CalendarMessages::invalidIsoDate($field), $field);
		}
		$zone = new DateTimeZone('UTC');
		if ($start->hasTime() && isset($start['TZID'])) {
			$tzid = (string)$start['TZID'];
			try { $resolved = TimeZoneUtil::getTimeZone($tzid, $calendar, true); }
			catch (\Throwable) { $resolved = null; }
			if ($resolved === null) { throw CalendarException::conflict(RecurrenceMessages::seriesZoneUnknown($tzid)); }
			$zone = $resolved;
		}
		$rid = clone $start;
		$rid->name = 'RECURRENCE-ID';
		$format = !$start->hasTime() ? 'Ymd' : (str_ends_with($start->getValue(), 'Z') ? 'Ymd\THis\Z' : 'Ymd\THis');
		$rid->setValue($date->setTimezone($zone)->format($format));
		if (!self::readsBack($rid, $date)) {
			// A local time that daylight saving time repeats or skips reads back as another instant: never one identity for two.
			throw new CalendarArgumentException(CalendarMessages::invalidIsoDate($field), $field);
		}
		return new self($date, $rid);
	}

	/**
	 * @param DateProperty $rid RECURRENCE-ID written in the series' representation.
	 * @param DateTimeImmutable $date Instant, or civil day at UTC midnight, that was requested.
	 * @return bool Whether Sabre reads the written value back as exactly the requested instant or day.
	 */
	private static function readsBack(DateProperty $rid, DateTimeImmutable $date): bool {
		$read = $rid->getDateTime(new DateTimeZone('UTC'));
		return $rid->hasTime() ? $read->getTimestamp() === $date->getTimestamp() : $read->format('Y-m-d') === $date->format('Y-m-d');
	}

	/**
	 * @param DateProperty $property Original RID from an external override, possibly in an equivalent timezone.
	 * @return bool Same civil DATE or exact DATE-TIME instant; DATE never matches DATE-TIME.
	 */
	public function matches(DateProperty $property): bool {
		return self::sameIdentity($this->rid, $property);
	}

	/**
	 * @param DateProperty $left Original DATE or DATE-TIME, in its own stored timezone representation.
	 * @param DateProperty $right Candidate DTSTART or RECURRENCE-ID, possibly in an equivalent timezone.
	 * @return bool Same civil day for DATE, or same instant for DATE-TIME; mixed value types never match.
	 */
	public static function sameIdentity(DateProperty $left, DateProperty $right): bool {
		if ($left->hasTime() !== $right->hasTime()) { return false; }
		$zone = new DateTimeZone('UTC');
		$a = $left->getDateTime($zone); $b = $right->getDateTime($zone);
		return $left->hasTime() ? $a->getTimestamp() === $b->getTimestamp() : $a->format('Y-m-d') === $b->format('Y-m-d');
	}

	/** @param VEvent $event Selected override to attach or update. @return void Restores the original master's value type/TZID while preserving unrelated RID parameters. */
	public function applyTo(VEvent $event): void {
		$canonical = $this->property();
		$rid = clone ($event->{'RECURRENCE-ID'} ?? $canonical);
		$rid->setValue($canonical->getValue());
		unset($rid['VALUE'], $rid['TZID']);
		foreach (['VALUE', 'TZID'] as $parameter) { if (isset($canonical[$parameter])) { $rid[$parameter] = (string)$canonical[$parameter]; } }
		unset($event->{'RECURRENCE-ID'});
		$event->add($rid);
	}

	/** @return DateProperty A fresh RID node; callers cannot mutate the identity by attaching or editing it. */
	public function property(): DateProperty { return clone $this->rid; }

	/** @return string Original civil day, or normalized UTC ISO instant usable as recurrenceId. */
	public function value(): string {
		return $this->date->format($this->rid->hasTime() ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d');
	}
}
