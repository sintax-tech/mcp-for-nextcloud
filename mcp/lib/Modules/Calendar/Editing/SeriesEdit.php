<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use Closure;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceRule;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Creation\RecurringSeries;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarSchema;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\TimeZoneUtil;

/**
 * A change of a whole recurring series in calendar_update_event: its dates, its repetition or its guests, or a single
 * event given a repetition. Without calendar.recurrence the published limits stay exactly as they were (dates and
 * guests of a series refused, text and reminders allowed). With it, only the organizer, or anybody when nobody is
 * invited, may change the series; the repetition is validated and written as a new one ({@see RecurrenceInput}), the
 * changed occurrences other clients stored are kept verbatim, and a change that would leave one of them, or an
 * excluded date, off the occurrences of the new series is refused before anything is written, never remapped.
 */
final class SeriesEdit {
	/**
	 * @param GrantPolicy $grants the MCP policy
	 * @param EventBuilder $builder timing of the master
	 * @param StoredRepetition $repetition the stored repetition, read back
	 * @param RecurrenceInput $input validation of a repetition
	 * @param RecurrenceWriter $writer RRULE, RDATE and EXDATE on the master
	 * @param SeriesSample $samples Sabre's reading of the series
	 */
	public function __construct(
		private GrantPolicy $grants,
		private EventBuilder $builder,
		private StoredRepetition $repetition,
		private RecurrenceInput $input,
		private RecurrenceWriter $writer,
		private SeriesSample $samples,
	) {
	}

	/**
	 * Decides whether the update changes a series, and admits it.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId acting user
	 * @param StoredEvent $stored event as stored, before any change
	 * @param bool $timing whether start, end, all-day flag or zone change
	 * @param bool $guests whether the guest list changes
	 * @param Closure(): bool $isOrganizer whether the acting user organizes the event
	 * @return bool whether this update is a series change that {@see apply()} must complete
	 * @throws CalendarException with the published refusal when calendar.recurrence is missing, or when the actor may not change the series
	 * @throws PolicyUnavailable when the grant cannot be read now, which never reads as an allow
	 */
	public function admit(array $arguments, string $userId, StoredEvent $stored, bool $timing, bool $guests, Closure $isOrganizer): bool {
		$recurrence = array_key_exists('recurrence', $arguments);
		$recurring = $stored->recurring();
		if (!$recurrence && !($recurring && ($timing || $guests))) {
			return false;
		}
		if (!$this->grants->granted($userId, CalendarSchema::MODULE, RecurringSeries::OPERATION)) {
			throw match (true) {
				$recurrence => CalendarException::blocked(ArgumentGrants::message('recurrence', CalendarSchema::MODULE . '.' . RecurringSeries::OPERATION)),
				$timing => CalendarException::conflict(CalendarMessages::recurringTiming()),
				default => CalendarException::blocked(CalendarMessages::recurringAttendees()),
			};
		}
		$master = $stored->master() ?? throw CalendarException::notFound();
		if ($recurring && array_key_exists('allDay', $arguments) && (bool)$arguments['allDay'] === $master->DTSTART->hasTime()) {
			throw CalendarException::conflict(RecurrenceMessages::seriesAllDay());
		}
		if ($this->invited($stored->vcalendar) && !$isOrganizer()) {
			throw CalendarException::blocked(CalendarMessages::notOrganizer());
		}
		return true;
	}

	/**
	 * The zone the dates of a series are written in when they change: the TZID of its start, resolved as Sabre resolves
	 * it (IANA names, Windows aliases and the VTIMEZONE of the object), so local times and daylight saving time stay
	 * where they were. A TZID Sabre cannot resolve with certainty refuses the change instead of falling back to UTC.
	 *
	 * @param StoredEvent $stored event as stored, before any change
	 * @return DateTimeZone|null the zone, or null when the start has no TZID or is a day
	 * @throws CalendarException when the TZID cannot be resolved to an IANA zone
	 */
	public function zone(StoredEvent $stored): ?DateTimeZone {
		return $this->resolve($stored->master() ?? throw CalendarException::notFound(), $stored->vcalendar);
	}

	/**
	 * @param VEvent $event event whose start zone is resolved, as it stands
	 * @param VCalendar $calendar calendar object holding the VTIMEZONE its TZID may name
	 * @return DateTimeZone|null the zone, or null when the start has no TZID (UTC or floating) or is a day
	 * @throws CalendarException when the TZID cannot be resolved to an IANA zone
	 */
	private function resolve(VEvent $event, VCalendar $calendar): ?DateTimeZone {
		if (!$event->DTSTART->hasTime() || !isset($event->DTSTART['TZID'])) {
			return null;
		}
		$tzid = (string)$event->DTSTART['TZID'];
		try {
			$zone = TimeZoneUtil::getTimeZone($tzid, $calendar, true);
		} catch (\Throwable) {
			$zone = null;
		}
		if ($zone === null || !in_array($zone->getName(), DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
			throw CalendarException::conflict(RecurrenceMessages::seriesZoneUnknown($tzid));
		}
		return $zone;
	}

	/**
	 * Completes an admitted series change on the master, after its timing, text and guests were set. Only an explicit
	 * `recurrence` rewrites the repetition. A moved start keeps the stored repetition byte for byte and only checks it
	 * still describes the series (a repetition this app cannot express refuses the move); a new end or new guests leave
	 * the repetition and its starts untouched.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param StoredEvent $before event as stored, before any change
	 * @param VEvent $master master being changed, inside the calendar object that is written
	 * @param bool $startsMove whether the start or its zone changes, which moves every occurrence
	 * @return void the master carries the validated repetition
	 * @throws CalendarException when the stored repetition cannot be checked or a changed occurrence would be left out
	 * @throws CalendarArgumentException when the repetition is invalid or leaves no occurrence
	 */
	public function apply(array $arguments, StoredEvent $before, VEvent $master, bool $startsMove): void {
		$rule = $this->rewrite($arguments, $before, $master, $startsMove);
		if ($rule === null) {
			return;
		}
		$plain = new VCalendar(['PRODID' => EventBuilder::PRODID]);
		$plain->add(clone $master);
		unset($plain->VEVENT->EXDATE);
		if ($this->samples->missing($plain, (string)$master->UID, $this->overrides($before->vcalendar), $rule->count !== null) !== []) {
			throw CalendarException::conflict(RecurrenceMessages::changedOccurrencesOff());
		}
	}

	/**
	 * The repetition part of {@see apply()}, without its final check of the changed occurrences: a split counts the
	 * exceptions it would lose itself, so the user learns how many to adjust.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param StoredEvent $before event as stored, before any change
	 * @param VEvent $master master being changed, inside the calendar object that is written
	 * @param bool $startsMove whether the start or its zone changes, which moves every occurrence
	 * @param bool $exclusionsCounted whether the caller counts the kept excluded dates that no longer fit, as a split
	 *                                does; excluded dates given explicitly in this call are always checked here
	 * @return RecurrenceRule|null the validated repetition the master now describes, or null when nothing about it changes
	 * @throws CalendarException when the stored repetition cannot be read
	 * @throws CalendarArgumentException when the repetition is invalid or leaves no occurrence
	 */
	public function rewrite(array $arguments, StoredEvent $before, VEvent $master, bool $startsMove, bool $exclusionsCounted = false): ?RecurrenceRule {
		$current = $this->builder->timing($master);
		$allDay = $current['allDay'];
		if (!array_key_exists('recurrence', $arguments) && !$startsMove) {
			return null;
		}
		// The zone of the start as it stands now: a TZID the builder cannot read (a Windows alias) is resolved as Sabre
		// resolves it, while a start without TZID (now in UTC) stays in UTC, never the zone it had before.
		$zone = $current['timeZone'] ?? $this->resolve($master, $before->vcalendar);
		$timing = new EventTiming($current['start'], $current['end'], $allDay, $zone);
		if (array_key_exists('recurrence', $arguments)) {
			$recurrence = (array)$arguments['recurrence'];
			if (!array_key_exists('exceptDates', $recurrence)) {
				$kept = $this->repetition->exceptDates($master, $allDay) ?? throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
				$recurrence += $kept === [] ? [] : ['exceptDates' => $kept];
			}
			$rule = $this->input->parse($recurrence, $timing);
			$this->writer->apply($master, $rule, $timing);
		} else {
			// Validation only: the stored RRULE, RDATE and EXDATE stay exactly as they are.
			$stored = $this->repetition->read($master, $allDay) ?? throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
			$rule = $this->input->parse($stored, $timing);
		}
		$plain = new VCalendar(['PRODID' => EventBuilder::PRODID]);
		$plain->add(clone $master);
		$given = array_key_exists('exceptDates', (array)($arguments['recurrence'] ?? []));
		$checked = $exclusionsCounted && !$given
			? new RecurrenceRule($rule->frequency, $rule->interval, $rule->count, $rule->until, $rule->byDay, $rule->byMonthDay, $rule->byMonth, $rule->dates, [])
			: $rule;
		$this->samples->verify($plain, (string)$master->UID, $checked);
		return $rule;
	}

	/**
	 * @param VCalendar $calendar calendar object as stored
	 * @return list<int> the original instants (RECURRENCE-ID) of the changed occurrences it holds
	 */
	private function overrides(VCalendar $calendar): array {
		$out = [];
		foreach ($calendar->select('VEVENT') as $event) {
			if (isset($event->{'RECURRENCE-ID'})) {
				$out[] = $event->{'RECURRENCE-ID'}->getDateTime(new DateTimeZone('UTC'))->getTimestamp();
			}
		}
		return $out;
	}

	/**
	 * @param VCalendar $calendar calendar object as stored
	 * @return bool whether the master or any changed occurrence invites somebody
	 */
	private function invited(VCalendar $calendar): bool {
		foreach ($calendar->select('VEVENT') as $event) {
			if (isset($event->ATTENDEE)) {
				return true;
			}
		}
		return false;
	}
}
