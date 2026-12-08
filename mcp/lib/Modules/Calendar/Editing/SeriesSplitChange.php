<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Composing\EventGuestChange;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventAlarms, EventBuilder, ExplicitDates};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use Sabre\VObject\Component\{VCalendar, VEvent};

/**
 * The fields of a whole-series update, applied only to the new series of a split: text, timing, guests, reminders and
 * repetition, with the same rules as {@see UpdateEventDraft} and {@see SeriesEdit}. Whether the changed series still
 * holds its exceptions is counted afterwards by the split, never repaired here.
 */
final class SeriesSplitChange {
	/** Arguments that change the event text. */
	private const TEXT_FIELDS = ['summary', 'location', 'description'];
	/** Arguments that change the event timing. */
	private const TIMING_FIELDS = ['start', 'end', 'allDay', 'timeZone'];

	/**
	 * @param SeriesEdit $series Repetition and series timing rules of the whole-series update.
	 * @param EventBuilder $builder Text, timing and guest writer.
	 * @param DateInput $dates Strict parsing of public timing arguments.
	 * @param AttendeeResolver $attendees Internal attendee IDs resolved through the native account directory.
	 * @param ExplicitDates $explicit RDATE and EXDATE values, merged by identity.
	 * @param EventGuestChange|null $guestChanges Optional external partition admission and released attendee replacement.
	 */
	public function __construct(private SeriesEdit $series, private EventBuilder $builder, private DateInput $dates, private AttendeeResolver $attendees,
		private ExplicitDates $explicit = new ExplicitDates(), private ?EventGuestChange $guestChanges = null) {}

	/**
	 * @param array<string, mixed> $arguments Validated update arguments; splitFrom and the identifying fields are ignored.
	 * @param string $userId Actor already admitted by {@see SeriesSplitPolicy}.
	 * @param VCalendar $series New series, changed in place.
	 * @return void Nothing changes when only splitFrom is given.
	 * @throws CalendarException When the series cannot be read or an all-day series would become timed.
	 * @throws CalendarArgumentException When a date, guest, reminder or repetition is invalid.
	 */
	public function apply(array $arguments, string $userId, VCalendar $series): void {
		$before = new StoredEvent(0, '', '', clone $series);
		$master = (new StoredEvent(0, '', '', $series))->master() ?? throw CalendarException::notFound();
		$timing = array_intersect_key($arguments, array_flip(self::TIMING_FIELDS));
		$guests = array_key_exists('attendees', $arguments) || array_key_exists('external_guests', $arguments);
		// Authority was decided for the whole split by SeriesSplitPolicy; admission keeps the series rules themselves.
		$admitted = $this->series->admit($arguments, $userId, $before, $timing !== [], $guests, static fn (): bool => true);
		if ($timing !== []) {
			$this->builder->setTiming($master, (new EventTimingChange($this->builder, $this->dates))->merge($master, $timing, $admitted ? $this->series->zone($before) : null));
		}
		$this->builder->setText($master, array_intersect_key($arguments, array_flip(self::TEXT_FIELDS)));
		if ($this->guestChanges !== null && $guests) {
			$this->guestChanges->apply($master, $arguments, $userId);
		} elseif (array_key_exists('external_guests', $arguments)) {
			throw CalendarException::blocked(CalendarMessages::DAV_FAILURE);
		} elseif ($guests) {
			$uids = $arguments['attendees'] ?? [];
			if ($uids === []) {
				unset($master->ATTENDEE);
			} else {
				$organizer = $this->attendees->organizer($userId);
				$this->builder->setAttendees($master, $this->attendees->resolve($uids, $userId), $organizer['email'], $organizer['displayName']);
			}
		}
		if ($admitted) {
			$this->series->rewrite($arguments, $before, $master, array_intersect_key($timing, ['start' => true, 'timeZone' => true, 'allDay' => true]) !== [], true);
			if (array_key_exists('recurrence', $arguments)) { $this->keepMigrated($master, $before->master() ?? throw CalendarException::notFound(), (array)$arguments['recurrence']); }
		}
		EventAlarms::apply($master, $arguments);
		\OCA\Mcp\Modules\Calendar\Composing\EventAvailability::apply($master, $arguments, $series);
	}

	/**
	 * A new repetition is written from the public argument, which cannot express every imported value (a PERIOD, a TZID
	 * of its own, several properties). The dates the split migrated stay exactly as they were: a list the call leaves out
	 * is the migrated one, and a list the call gives is merged by identity, keeping each migrated value it names with its
	 * own parameters and duration and adding only the values it introduces. A migrated value the given list drops is
	 * counted as lost by {@see \OCA\Mcp\Modules\Calendar\Composing\SplitIdentities}.
	 *
	 * @param VEvent $master New master, after the repetition was written.
	 * @param VEvent $migrated The same master as the split migrated it, before any requested change.
	 * @param array<string, mixed> $recurrence The explicit repetition argument.
	 * @return void RDATE and EXDATE hold the migrated values the call keeps, then the values it adds.
	 * @throws CalendarException When a value cannot be read.
	 */
	private function keepMigrated(VEvent $master, VEvent $migrated, array $recurrence): void {
		foreach (['dates' => 'RDATE', 'exceptDates' => 'EXDATE'] as $field => $name) {
			$given = array_key_exists($field, $recurrence);
			$kept = $given ? $this->explicit->filter($migrated, $name, $this->explicit->keys($master, $name), true) : array_map(static fn ($property) => clone $property, $migrated->select($name));
			$added = $given ? $this->explicit->filter($master, $name, $this->explicit->keys($migrated, $name), false) : [];
			unset($master->{$name});
			foreach ([...$kept, ...$added] as $property) { $master->add($property); }
		}
	}
}
