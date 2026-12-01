<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use OCA\Mcp\Modules\Calendar\Presentation\{RecurrenceMessages, SeriesSplitMessages};
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * Divides one series at the original identity of a real occurrence after the first, as "this and the following" does
 * in the Calendar app, except that future overrides, RDATE and EXDATE move to the new series with their exact
 * identities instead of being dropped. Every part is decided by RECURRENCE-ID, never by the moved start of an override.
 * Both documents are clones: the stored object is never changed, and nothing is written here.
 */
final class SeriesPartition {
	/**
	 * @param NominalSet $nominal Native membership of identities in a series.
	 * @param ExplicitDates $dates RDATE and EXDATE divided value by value.
	 * @param RuleTruncation $rules The two ends of the RRULE.
	 * @param EventBuilder $builder Change stamp of the old master.
	 * @param IntendedRange $range End of one occurrence by the master's duration.
	 */
	public function __construct(private NominalSet $nominal, private ExplicitDates $dates, private RuleTruncation $rules, private EventBuilder $builder,
		private IntendedRange $range = new IntendedRange()) {}

	/**
	 * @param VCalendar $stored Stored object, already admitted; never changed.
	 * @param OccurrenceId $cut Original identity of the first occurrence of the new series.
	 * @param string $uid UID of the new series.
	 * @param DateTimeImmutable $now Change-stamp time.
	 * @return SplitSeries The truncated old object and the new one.
	 * @throws CalendarException On the first occurrence, an identity that is no occurrence, an explicit date outside the rule, or unreadable recurrence data.
	 */
	public function split(VCalendar $stored, OccurrenceId $cut, string $uid, DateTimeImmutable $now): SplitSeries {
		$old = clone $stored;
		$new = clone $stored;
		$oldMaster = $this->master($old);
		$series = (string)$oldMaster->UID;
		$key = InstanceKey::of($cut->property());
		$this->admit($old, $oldMaster, $series, $key);

		$newMaster = $this->master($new);
		$start = InstanceKey::of($newMaster->DTSTART);
		// DTSTART is always an occurrence: when it is not before the cut, it belongs to the new series and the old one
		// restarts at its own earliest date; a later original start stays an explicit date of the new series.
		$late = !InstanceKey::before($start, $key);
		$used = $this->nominal->ruleSlotsBefore($newMaster, $key);
		$additional = $this->dates->split($newMaster, 'RDATE', $key, true);
		if ($late && $start !== $key) {
			$original = clone $newMaster->DTSTART;
			$original->name = 'RDATE';
			$additional['after'][] = $original;
			++$additional['moved'];
		}
		$excluded = $this->dates->split($newMaster, 'EXDATE', $key, false);
		foreach (['RDATE', 'EXDATE'] as $name) { $this->replace($oldMaster, $name, $this->dates->split($oldMaster, $name, $key, false)['before']); }
		if ($late) { $this->restart($old, $oldMaster); } else { $this->rules->end($oldMaster, $cut); }
		$this->builder->touch($oldMaster, $now);
		$oldMaster->add('RELATED-TO', $uid, ['RELTYPE' => 'SIBLING']);

		$this->replace($newMaster, 'RDATE', $additional['after']);
		$this->replace($newMaster, 'EXDATE', $excluded['after']);
		$this->rebase($newMaster, $cut);
		// A PERIOD starting at the cut is the same occurrence as the new DTSTART only when it lasts exactly as long.
		$period = $this->dates->periodEnds($newMaster)[$key] ?? null;
		if ($period !== null && $period !== $this->range->end($newMaster, IntendedRange::start($key))) {
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
		$this->rules->remaining($newMaster, $used);
		$this->identity($newMaster, $uid, $series, $now);

		$exceptions = 0;
		foreach ($this->components($old, $series) as $event) {
			if (!InstanceKey::before(InstanceKey::of($event->{'RECURRENCE-ID'}), $key)) { $old->remove($event); }
		}
		foreach ($new->children() as $component) {
			if ($component === $newMaster || $component->name === 'VTIMEZONE' || !$component instanceof \Sabre\VObject\Component) { continue; }
			if ($component->name !== 'VEVENT' || (string)$component->UID !== $series || InstanceKey::before(InstanceKey::of($component->{'RECURRENCE-ID'}), $key)) {
				$new->remove($component);
				continue;
			}
			$component->UID = $uid;
			++$exceptions;
		}
		return new SplitSeries($old, $new, $uid, $exceptions, $additional['moved'], $excluded['moved']);
	}

	/**
	 * @param VCalendar $calendar Old object.
	 * @param VEvent $master Its master.
	 * @param string $series Original UID.
	 * @param string $key Key of the cut.
	 * @return void The cut is a live occurrence after the first live one, on the rule when there is one.
	 * @throws CalendarException With the guidance of each refusal.
	 */
	private function admit(VCalendar $calendar, VEvent $master, string $series, string $key): void {
		// Every override must be placeable by its RECURRENCE-ID before any of them is assigned to a side.
		$overrides = [];
		foreach ($this->components($calendar, $series) as $event) {
			$overrides[InstanceKey::of($event->{'RECURRENCE-ID'})] = strtoupper(trim((string)$event->STATUS)) !== 'CANCELLED';
		}
		$excluded = $this->nominal->excluded($master);
		// As in Sabre, an override takes precedence over the EXDATE of its identity; a cancelled one is no live occurrence.
		$live = static fn (string $identity): bool => $overrides[$identity] ?? !in_array($identity, $excluded, true);
		if (!$this->nominal->contains($master, $key) || !$live($key)) {
			throw CalendarException::blocked(SeriesSplitMessages::notOccurrence());
		}
		if (isset($master->RRULE) && $key !== InstanceKey::of($master->DTSTART) && !$this->nominal->isRuleSlot($master, $key)) {
			throw CalendarException::blocked(SeriesSplitMessages::outOfPhase());
		}
		if (!$this->nominal->realBefore($master, $key, $live)) {
			throw CalendarException::blocked(SeriesSplitMessages::firstOccurrence());
		}
	}

	/**
	 * @param VCalendar $calendar Object.
	 * @param string $series Original UID.
	 * @return list<VEvent> Overrides of the series, each with a readable RECURRENCE-ID of the master's value type and no RANGE.
	 * @throws CalendarException When an override cannot be placed exactly.
	 */
	private function components(VCalendar $calendar, string $series): array {
		$master = $this->master($calendar);
		$overrides = [];
		foreach ($calendar->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if ($rid === null || (string)$event->UID !== $series) { continue; }
			if (!$rid instanceof DateProperty || $rid->hasTime() !== $master->DTSTART->hasTime() || isset($rid['RANGE'])) {
				throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
			}
			$overrides[] = $event;
		}
		return $overrides;
	}

	/** @param VCalendar $calendar Object. @return VEvent Its only master. @throws CalendarException Without exactly one readable master. */
	private function master(VCalendar $calendar): VEvent {
		$masters = [];
		foreach ($calendar->select('VEVENT') as $event) {
			if (!isset($event->{'RECURRENCE-ID'})) { $masters[] = $event; }
		}
		if (count($masters) !== 1 || !$masters[0]->DTSTART instanceof DateProperty) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		return $masters[0];
	}

	/** @param VEvent $master Master. @param string $name RDATE or EXDATE. @param list<\Sabre\VObject\Property> $properties Values it keeps. @return void The properties replace the old ones. */
	private function replace(VEvent $master, string $name, array $properties): void {
		unset($master->{$name});
		foreach ($properties as $property) { $master->add($property); }
	}

	/**
	 * The old series of a cut at or before the original start holds only explicit dates before the cut: no rule slot
	 * precedes DTSTART. Its earliest date becomes its start, in the representation of the original start, with the same
	 * duration; a PERIOD, with a duration of its own, or a date that start cannot represent exactly refuses the split.
	 *
	 * @param VCalendar $calendar Old object.
	 * @param VEvent $master Its master, already holding only the explicit dates before the cut.
	 * @return void The master starts at its earliest date, which is no longer an explicit date, and has no RRULE.
	 * @throws CalendarException When the earliest date cannot become the start exactly.
	 */
	private function restart(VCalendar $calendar, VEvent $master): void {
		$earliest = $this->dates->earliest($master, 'RDATE');
		if ($earliest === null || $earliest['period']) { throw CalendarException::blocked(SeriesSplitMessages::earlierUnrepresentable()); }
		$key = $earliest['key'];
		$value = $key[0] === 'T' ? gmdate('Y-m-d\TH:i:s\Z', (int)substr($key, 1)) : substr($key, 1);
		try {
			$anchor = OccurrenceId::parse($value, $master, $calendar, 'splitFrom');
		} catch (CalendarException|CalendarArgumentException) {
			throw CalendarException::blocked(SeriesSplitMessages::earlierUnrepresentable());
		}
		$this->dates->remove($master, 'RDATE', $key);
		unset($master->RRULE);
		$this->rebase($master, $anchor);
	}

	/**
	 * @param VEvent $master New master, still with the original start.
	 * @param OccurrenceId $cut Original identity of the cut.
	 * @return void DTSTART is the cut in the original representation; DTEND keeps the exact duration in its own, or in UTC
	 *              when its own local time would read back as another instant.
	 */
	private function rebase(VEvent $master, OccurrenceId $cut): void {
		$utc = new DateTimeZone('UTC');
		$start = $master->DTSTART;
		$end = $master->DTEND;
		$dtstart = $cut->property();
		$dtstart->name = 'DTSTART';
		if ($end instanceof DateProperty) {
			$until = clone $end;
			if (!$start->hasTime()) {
				$days = (int)$start->getDateTime($utc)->diff($end->getDateTime($utc))->format('%r%a');
				$until->setValue($cut->date->modify(sprintf('%+d days', $days))->format('Ymd'));
			} else {
				$instant = $cut->date->modify(sprintf('%+d seconds', $end->getDateTime($utc)->getTimestamp() - $start->getDateTime($utc)->getTimestamp()));
				$until->setValue(match (true) {
					isset($end['TZID']) => $instant->setTimezone($end->getDateTime()->getTimezone())->format('Ymd\THis'),
					str_ends_with($end->getValue(), 'Z') => $instant->setTimezone($utc)->format('Ymd\THis\Z'),
					default => $instant->setTimezone($utc)->format('Ymd\THis'),
				});
				if ($until->getDateTime($utc)->getTimestamp() !== $instant->getTimestamp()) {
					// A local end daylight saving time repeats reads back as another instant: UTC keeps the exact duration.
					unset($until['TZID']);
					$until->setValue($instant->setTimezone($utc)->format('Ymd\THis\Z'));
				}
			}
			unset($master->DTEND);
			$master->add($until);
		}
		unset($master->DTSTART);
		$master->add($dtstart);
	}

	/**
	 * @param VEvent $master New master.
	 * @param string $uid New UID.
	 * @param string $series Original UID.
	 * @param DateTimeImmutable $now Creation time.
	 * @return void A new series in its own right, related to the old one, inviting its attendees again, as the Calendar app does.
	 */
	private function identity(VEvent $master, string $uid, string $series, DateTimeImmutable $now): void {
		$utc = $now->setTimezone(new DateTimeZone('UTC'));
		$master->UID = $uid;
		unset($master->{'RECURRENCE-ID'}, $master->SEQUENCE, $master->CREATED, $master->DTSTAMP, $master->{'LAST-MODIFIED'});
		$master->add('SEQUENCE', 0);
		$master->add('CREATED', $utc);
		$master->add('DTSTAMP', $utc);
		$master->add('LAST-MODIFIED', $utc);
		$master->add('RELATED-TO', $series, ['RELTYPE' => 'SIBLING']);
		foreach ($master->select('ATTENDEE') as $attendee) { $attendee['RSVP'] = 'TRUE'; }
	}
}
