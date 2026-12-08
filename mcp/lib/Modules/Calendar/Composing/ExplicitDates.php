<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;
use Sabre\VObject\Property\ICalendar\Period;
use Sabre\VObject\TimeZoneUtil;
use Sabre\VObject\Component\VEvent;

/**
 * The RDATE and EXDATE values of a master, value by value. Each property keeps its own parameters (TZID, VALUE) when it
 * is divided, and a PERIOD is compared by its start while keeping the whole period.
 */
final class ExplicitDates {
	/**
	 * @param VEvent $event Master holding the properties.
	 * @param string $name RDATE or EXDATE.
	 * @return list<string> The {@see InstanceKey} of every value of every property with that name.
	 * @throws CalendarException When a value cannot be read as a date, an instant or a period.
	 */
	public function keys(VEvent $event, string $name): array {
		$keys = [];
		foreach ($event->select($name) as $property) {
			foreach ($this->entries($property) as [, $key]) { $keys[] = $key; }
		}
		return $keys;
	}

	/**
	 * @param VEvent $event Master holding the properties; never changed here.
	 * @param string $name RDATE or EXDATE.
	 * @param string $cut Key of the original identity of the cut.
	 * @param bool $dropCut Whether a DATE or DATE-TIME value equal to the cut is left out of the later part, because it becomes the new start.
	 * @return array{before: list<Property>, after: list<Property>, moved: int} Detached copies of the properties holding the values strictly before the cut, those holding the values at or after it, and how many values the later part keeps.
	 * @throws CalendarException When a value cannot be read.
	 */
	public function split(VEvent $event, string $name, string $cut, bool $dropCut): array {
		$before = $after = [];
		$moved = 0;
		foreach ($event->select($name) as $property) {
			$early = $late = [];
			foreach ($this->entries($property) as [$part, $key]) {
				if (InstanceKey::before($key, $cut)) { $early[] = $part; continue; }
				if ($dropCut && $key === $cut && !$property instanceof Period) { continue; }
				$late[] = $part;
			}
			if ($early !== []) { $before[] = $this->copy($property, $early); }
			if ($late !== []) { $after[] = $this->copy($property, $late); $moved += count($late); }
		}
		return ['before' => $before, 'after' => $after, 'moved' => $moved];
	}

	/**
	 * @param VEvent $event Master holding the properties.
	 * @param string $name RDATE or EXDATE.
	 * @return array{key: string, period: bool}|null The earliest value and whether it is a PERIOD, or null without values.
	 * @throws CalendarException When a value cannot be read.
	 */
	public function earliest(VEvent $event, string $name): ?array {
		$earliest = null;
		foreach ($event->select($name) as $property) {
			foreach ($this->entries($property) as [, $key]) {
				if ($earliest === null || InstanceKey::before($key, $earliest['key'])) { $earliest = ['key' => $key, 'period' => $property instanceof Period]; }
			}
		}
		return $earliest;
	}

	/**
	 * @param VEvent $event Master holding the properties.
	 * @return array<string, int> End of every RDATE PERIOD, as a Unix timestamp, by the key of its start.
	 * @throws CalendarException When a period cannot be read, or periods of one start end differently, in any order.
	 */
	public function periodEnds(VEvent $event): array {
		$ends = [];
		foreach ($event->select('RDATE') as $property) {
			if (!$property instanceof Period) { continue; }
			try {
				$zone = isset($property['TZID']) ? TimeZoneUtil::getTimeZone((string)$property['TZID'], $property->root, true) : new DateTimeZone('UTC');
				foreach ($property->getParts() as $part) {
					[$from, $to] = explode('/', (string)$part, 2) + [1 => ''];
					$start = DateTimeParser::parse($from, $zone);
					$end = str_starts_with($to, 'P') || str_starts_with($to, '-P') ? $start->add(DateTimeParser::parseDuration($to)) : DateTimeParser::parse($to, $zone);
					$key = InstanceKey::instant($start, true);
					// Two periods of one start with different ends describe two occurrences of one identity: never guessed.
					if (isset($ends[$key]) && $ends[$key] !== $end->getTimestamp()) { throw new \UnexpectedValueException('Conflicting periods'); }
					$ends[$key] = $end->getTimestamp();
				}
			} catch (\Throwable) {
				throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
			}
		}
		return $ends;
	}

	/**
	 * @param VEvent $event Master holding the properties; never changed here.
	 * @param string $name RDATE or EXDATE.
	 * @param list<string> $keys Instance keys.
	 * @param bool $inside Whether to keep the values whose key is in the list, or the values whose key is not.
	 * @return list<Property> Detached copies holding only those values, each with its own parameters; a PERIOD keeps its duration.
	 * @throws CalendarException When a value cannot be read.
	 */
	public function filter(VEvent $event, string $name, array $keys, bool $inside): array {
		$out = [];
		foreach ($event->select($name) as $property) {
			$parts = [];
			foreach ($this->entries($property) as [$part, $key]) { if (in_array($key, $keys, true) === $inside) { $parts[] = $part; } }
			if ($parts !== []) { $out[] = $this->copy($property, $parts); }
		}
		return $out;
	}

	/**
	 * @param VEvent $event Master whose properties are changed in place.
	 * @param string $name RDATE or EXDATE.
	 * @param string $key Value to remove, compared as an instance key.
	 * @return void Every other value keeps its property and parameters; an emptied property is removed.
	 * @throws CalendarException When a value cannot be read.
	 */
	public function remove(VEvent $event, string $name, string $key): void {
		foreach ($event->select($name) as $property) {
			$kept = [];
			foreach ($this->entries($property) as [$part, $value]) { if ($value !== $key) { $kept[] = $part; } }
			if ($kept === []) { $event->remove($property); } else { $property->setParts($kept); }
		}
	}

	/**
	 * @param Property $property One RDATE or EXDATE, possibly with several values.
	 * @return list<array{string, string}> Each raw value with its instance key.
	 * @throws CalendarException When the property holds something other than dates, instants or periods.
	 */
	private function entries(Property $property): array {
		try {
			$parts = array_values(array_map('strval', $property->getParts()));
			if ($property instanceof Period) {
				$zone = isset($property['TZID']) ? TimeZoneUtil::getTimeZone((string)$property['TZID'], $property->root, true) : new DateTimeZone('UTC');
				return array_map(static fn (string $part): array => [$part, InstanceKey::instant(DateTimeParser::parse(explode('/', $part)[0], $zone), true)], $parts);
			}
			if (!$property instanceof DateProperty) { throw new \UnexpectedValueException('Not a date list'); }
			$values = array_values($property->getDateTimes(new DateTimeZone('UTC')));
			if (count($values) !== count($parts)) { throw new \UnexpectedValueException('Unaligned date list'); }
			$entries = [];
			foreach ($parts as $index => $part) { $entries[] = [$part, InstanceKey::instant($values[$index], $property->hasTime())]; }
			return $entries;
		} catch (\Throwable) {
			// An imported value Sabre cannot place in time is never guessed; the split refuses instead.
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
	}

	/** @param Property $property Original property. @param list<string> $parts Values it keeps. @return Property Detached copy with the same parameters. */
	private function copy(Property $property, array $parts): Property {
		$copy = clone $property;
		$copy->setParts($parts);
		return $copy;
	}
}
