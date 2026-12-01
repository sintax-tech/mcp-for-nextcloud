<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventAlarms, EventBuilder};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use Sabre\VObject\Component\VCalendar;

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
	 */
	public function __construct(private SeriesEdit $series, private EventBuilder $builder, private DateInput $dates, private AttendeeResolver $attendees) {}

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
		$guests = array_key_exists('attendees', $arguments);
		// Authority was decided for the whole split by SeriesSplitPolicy; admission keeps the series rules themselves.
		$admitted = $this->series->admit($arguments, $userId, $before, $timing !== [], $guests, static fn (): bool => true);
		if ($timing !== []) {
			$this->builder->setTiming($master, (new EventTimingChange($this->builder, $this->dates))->merge($master, $timing, $admitted ? $this->series->zone($before) : null));
		}
		$this->builder->setText($master, array_intersect_key($arguments, array_flip(self::TEXT_FIELDS)));
		if ($guests) {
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
		}
		EventAlarms::apply($master, $arguments);
	}
}
