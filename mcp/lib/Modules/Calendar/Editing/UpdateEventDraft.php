<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;

use OCA\Mcp\Modules\Calendar\Composing\EventGuestChange;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Composing\EventTiming;
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCP\AppFramework\Utility\ITimeFactory;
use Sabre\VObject\Component\VEvent;
use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;

/**
 * calendar_update_event: changes text and, for non-recurring events, timing of the master VEVENT; with calendar.recurrence
 * also the dates, repetition and guests of a whole series (see {@see SeriesEdit}).
 *
 * The write itself goes through the CalDAV pipeline (CalendarDav) with If-Match always set to the
 * ETag that was just read, so a concurrent edit by somebody else loses instead of overwriting.
 */
final class UpdateEventDraft implements \OCA\Mcp\Modules\Calendar\Approval\CalendarDraft {
	/** Arguments that change the event text. */
	private const TEXT_FIELDS = ['summary', 'location', 'description'];
	/** Arguments that change the event timing. */
	private const TIMING_FIELDS = ['start', 'end', 'allDay', 'timeZone'];

	/**
	 * @param ScopedCalendarAccess $access the calendars the tools may reach: native visibility and ACL, narrowed by the resource scope
	 * @param SharedGuard $guard confirmation gate for calendars of somebody else
	 * @param CalendarDav $dav the official write pipeline
	 * @param CalendarStore $store calendar storage port, used to read the event back
	 * @param EventRepository $events event lookup with classification and ETag checks
	 * @param EventBuilder $builder VEVENT changes
	 * @param EventMapper $mapper output mapping
	 * @param DateInput $dates date parsing
	 * @param AttendeeResolver $attendees internal guest list
	 * @param Scheduling $scheduling honest report of what was scheduled
	 * @param ITimeFactory $time clock
	 * @param SeriesEdit $series the change of a whole series and its grant
	 * @param \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity Read-only native indexing and invitation admission on every preparation.
	 * @param OccurrenceDraft $occurrences Separately admitted change of one original occurrence or its own participation answer.
	 * @param SeriesSplitDraft $splits Separately admitted two-series preparation and single-attempt effect.
	 * @param EventGuestChange|null $guestChanges Optional external partition admission and released attendee replacement.
	 */
	public function __construct(
		private ScopedCalendarAccess $access,
		private SharedGuard $guard,
		private CalendarDav $dav,
		private CalendarStore $store,
		private EventRepository $events,
		private EventBuilder $builder,
		private EventMapper $mapper,
		private DateInput $dates,
		private AttendeeResolver $attendees,
		private Scheduling $scheduling,
		private ITimeFactory $time,
		private SeriesEdit $series,
		private \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity,
		private OccurrenceDraft $occurrences,
		private SeriesSplitDraft $splits,
		private ?EventGuestChange $guestChanges = null,
	) {}

	/**
	 * @param array{calendar: string, uid: string, summary?: string, start?: string, end?: string, allDay?: bool, timeZone?: string, location?: string, description?: string, attendees?: list<string>, send_invitations?: bool, etag?: string, confirm_shared?: bool, availability?: 'busy'|'free', alarms?: list<array{minutesBefore:int, description?:string}>} $arguments tool arguments, already validated against the schema
	 * @param string $userId authenticated UID
	 * @return array{content: list<array{type:string, text:string}>} updated event item plus etag and scheduling
	 * @throws CalendarException when not visible, not writable, changed meanwhile or a recurring timing change
	 * @throws CalendarArgumentException when nothing is given, dates are invalid or the guest list is refused
	 */
	public function execute(array $arguments, string $userId): array {
		$prepared = $this->prepare($arguments, $userId);
		return is_array($prepared) ? $prepared : $prepared->dispatch();
	}

	/**
	 * Validates and constructs the write without dispatching, so the registry can show its plan first.
	 *
	 * @param array<string, mixed> $arguments raw tool arguments
	 * @param string $userId authenticated user id
	 * @return \OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite|array{content: list<array{type:string, text:string}>} prepared write or SharedGuard refusal result
	 */
	public function prepare(array $arguments, string $userId): \OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite|array {
		if (array_key_exists('splitFrom', $arguments)) { return $this->splits->prepare($arguments, $userId); }
		if (array_key_exists('recurrenceId', $arguments) || array_key_exists('participationStatus', $arguments)) {
			return $this->occurrences->prepare($arguments, $userId);
		}
		$timingChanges = array_intersect_key($arguments, array_flip(self::TIMING_FIELDS));
		$textChanges = array_intersect_key($arguments, array_flip(self::TEXT_FIELDS));
		$guestChanges = array_key_exists('attendees', $arguments) || array_key_exists('external_guests', $arguments);
		if ($timingChanges === [] && $textChanges === [] && !$guestChanges && !array_key_exists('alarms', $arguments) && !array_key_exists('recurrence', $arguments) && !array_key_exists('availability', $arguments)) {
			throw new CalendarArgumentException(CalendarMessages::noFieldGiven());
		}
		$calendar = $this->access->resolveWritable($userId, $arguments['calendar']);
		if (($confirmation = $this->guard->confirm($calendar, $userId, $arguments)) !== null) {
			return $confirmation;
		}
		$stored = $this->events->forChange($calendar, $arguments['uid'], $userId, $arguments['etag'] ?? null);
		$before = new StoredEvent($stored->id, $stored->uri, $stored->etag, clone $stored->vcalendar, $stored->policy);
		$master = $stored->master() ?? throw CalendarException::notFound();
		$series = $this->series->admit($arguments, $userId, $before, $timingChanges !== [], $guestChanges, fn (): bool => $this->isOrganizer($master, $userId));
		if ($timingChanges !== []) {
			$this->builder->setTiming($master, $this->mergeTiming($master, $timingChanges, $series ? $this->series->zone($before) : null));
		}
		$this->builder->setText($master, $textChanges);
		if ($guestChanges) {
			if ($this->guestChanges !== null) {
				if (!$series && !$this->isOrganizer($master, $userId)) { throw CalendarException::blocked(CalendarMessages::notOrganizer()); }
				$this->guestChanges->apply($master, $arguments, $userId);
			} else {
				if (array_key_exists('external_guests', $arguments)) { throw CalendarException::blocked(CalendarMessages::DAV_FAILURE); }
				$this->replaceGuests($master, $arguments['attendees'] ?? [], $userId, $series);
			}
		}
		if ($series) {
			$this->series->apply($arguments, $before, $master, array_intersect_key($timingChanges, ['start' => true, 'timeZone' => true, 'allDay' => true]) !== []);
		}
		\OCA\Mcp\Modules\Calendar\Composing\EventAlarms::apply($master, $arguments);
		\OCA\Mcp\Modules\Calendar\Composing\EventAvailability::apply($master, $arguments, $stored->vcalendar);
		$this->builder->touch($master, $this->time->now());
		$notify = (bool)($arguments['send_invitations'] ?? false);
		$this->capacity->assertWritable($userId, $stored->vcalendar->serialize(), $before->vcalendar->serialize(), array_values(array_unique([$calendar->ownerPrincipal, 'principals/users/' . $userId])), $notify);
		// If-Match always carries the ETag just read, even when the client sent none, so a change
		// made between the read and the write loses instead of being overwritten (an ETag mismatch aborts the update).
		return new \OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite($calendar, null, $before, $stored->vcalendar, function () use ($calendar, $stored, $notify, $userId, $arguments, $before, $series): array {
			$map = function ($written, $row) use ($calendar, $notify, $series, $userId, $arguments): array {
				// The master is the VEVENT without RECURRENCE-ID, wherever the object stores it.
				$master = \OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan::master($written) ?? $written->VEVENT;
				$timing = $this->builder->timing($master);
				return $this->mapper->toItem($master, $timing['start'], $timing['end'], $calendar, Classification::FULL)
					+ ['etag' => $row['etag'], 'scheduling' => $this->scheduling->report($notify, $written, '', null, array_key_exists('external_guests', $arguments) ? $userId : null)]
					+ ($series ? \OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan::receipt($written) : []);
			};
			if (array_key_exists('alarms', $arguments)) {
				return \OCA\Mcp\Modules\Calendar\Writing\AlarmReceipt::dispatch($stored->vcalendar, $before->vcalendar, $this->events,
					fn () => $this->dav->update($userId, $calendar->uri, $stored->uri, $stored->etag, $stored->vcalendar->serialize(), $notify),
					fn () => $this->store->object($calendar->id, $stored->uri),
					$map,
				);
			}
			$this->dav->update($userId, $calendar->uri, $stored->uri, $stored->etag, $stored->vcalendar->serialize(), $notify);
			$row = $this->store->object($calendar->id, $stored->uri)
				?? throw new \RuntimeException(CalendarMessages::DAV_FAILURE);
			$written = $this->events->parse($row['data']) ?? throw new \RuntimeException(CalendarMessages::DAV_FAILURE);
			return SchemaBuilder::result($map($written, $row));
		});
	}

	/**
	 * Replaces the guest list of somebody else's event only when the caller may. A series change reaches here already
	 * admitted by {@see SeriesEdit::admit()}, which requires the organizer only when somebody is invited on the master or
	 * on a changed occurrence; any other event keeps the published organizer check.
	 *
	 * @param VEvent $master event being changed
	 * @param list<string> $uids internal account ids sent by the caller; an empty list removes every guest
	 * @param string $userId acting user
	 * @param bool $admitted whether the series change admission already decided who may change it
	 * @return void the event is changed in place
	 * @throws CalendarArgumentException when a UID cannot be invited
	 * @throws CalendarException when the guest list may not be changed here
	 */
	private function replaceGuests(VEvent $master, array $uids, string $userId, bool $admitted): void {
		if (!$admitted && !$this->isOrganizer($master, $userId)) {
			throw CalendarException::blocked(CalendarMessages::notOrganizer());
		}
		if ($uids === []) {
			unset($master->ATTENDEE);
			return;
		}
		$guests = $this->attendees->resolve($uids, $userId);
		$this->builder->setAttendees($master, $guests, $this->attendees->organizer($userId)['email'], $this->attendees->organizer($userId)['displayName']);
	}

	/**
	 * @param VEvent $event event to inspect
	 * @param string $userId acting user
	 * @return bool whether the acting account is the ORGANIZER of the event; an event with no
	 *                ORGANIZER is treated as the organizer's, since that is what the server stores
	 */
	private function isOrganizer(VEvent $event, string $userId): bool {
		if (!isset($event->ORGANIZER)) {
			return true;
		}
		return strtolower((string)$event->ORGANIZER) === 'mailto:' . strtolower($this->attendees->organizer($userId)['email']);
	}

	/**
	 * @param VEvent $master event being changed
	 * @param array{start?: string, end?: string, allDay?: bool, timeZone?: string} $changes requested timing changes
	 * @param \DateTimeZone|null $storedZone zone of a series start the builder cannot read itself, resolved by {@see SeriesEdit::zone()}
	 * @return EventTiming merged timing
	 * @throws CalendarArgumentException when all-day changes without both dates, or a value is invalid
	 */
	private function mergeTiming(VEvent $master, array $changes, ?\DateTimeZone $storedZone = null): EventTiming {
		return (new EventTimingChange($this->builder, $this->dates))->merge($master, $changes, $storedZone);
	}
}
