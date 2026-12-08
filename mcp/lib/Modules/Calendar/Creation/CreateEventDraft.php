<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Creation;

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
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;

/**
 * calendar_create_event: creates an event in a writable calendar, or a recurring series when `recurrence` is given
 * (see {@see RecurringSeries}).
 *
 * The write itself goes through the CalDAV pipeline (CalendarDav), so the event lands exactly as it
 * would if the user had created it in the Calendar app: same ACL, same validation, same trash, same
 * sync. Only the read-back goes through the store.
 */
final class CreateEventDraft implements \OCA\Mcp\Modules\Calendar\Approval\CalendarDraft {
	/**
	 * @param ScopedCalendarAccess $access the calendars the tools may reach: native visibility and ACL, narrowed by the resource scope
	 * @param SharedGuard $guard confirmation gate for calendars of somebody else
	 * @param CalendarDav $dav the official write pipeline
	 * @param CalendarStore $store calendar storage port, used to read the event back
	 * @param EventRepository $events UID/URI conflict checks
	 * @param EventBuilder $builder VEVENT construction
	 * @param EventMapper $mapper output mapping
	 * @param DateInput $dates date parsing
	 * @param AttendeeResolver $attendees internal guest list
	 * @param Scheduling $scheduling honest report of what was scheduled
	 * @param ITimeFactory $time clock
	 * @param RecurringSeries $series the optional repetition and its grant
	 * @param EventGuestChange|null $guestChanges Optional argument-gated external participant changes.
	 * @param \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity Read-only native indexing and invitation admission on every preparation.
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
		private RecurringSeries $series,
		private \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity,
		private ?EventGuestChange $guestChanges = null,
	) {}

	/**
	 * @param array{calendar: string, summary: string, start: string, end: string, allDay?: bool, timeZone?: string, location?: string, description?: string, attendees?: list<string>, send_invitations?: bool, confirm_shared?: bool, availability?: 'busy'|'free', alarms?: list<array{minutesBefore:int, description?:string}>, recurrence?: array<string, mixed>} $arguments tool arguments, already validated against the schema
	 * @param string $userId authenticated UID
	 * @return array{content: list<array{type:string, text:string}>} created event item plus etag and scheduling
	 * @throws CalendarException when the calendar is not visible, not writable, the UID is taken or the pipeline refuses
	 * @throws CalendarArgumentException on invalid dates, time zone, guest list or recurrence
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
		$calendar = $this->access->resolveWritable($userId, $arguments['calendar']);
		if (($confirmation = $this->guard->confirm($calendar, $userId, $arguments)) !== null) {
			return $confirmation;
		}
		if (array_key_exists('external_guests', $arguments) && $this->guestChanges === null) {
			throw CalendarException::blocked(CalendarMessages::DAV_FAILURE);
		}
		$timing = $this->dates->timing($arguments['start'], $arguments['end'], (bool)($arguments['allDay'] ?? false), $arguments['timeZone'] ?? null);
		$guests = $this->attendees->resolve($arguments['attendees'] ?? [], $userId);
		$organizer = $guests === [] ? null : $this->attendees->organizer($userId);
		$uid = \OCA\Mcp\Modules\Calendar\Composing\EventUid::random();
		$uri = $uid . '.ics';
		$this->events->assertFree($calendar, $uid, $uri);
		$text = array_intersect_key($arguments, ['summary' => true, 'location' => true, 'description' => true]);
		$vcalendar = $this->builder->create($uid, $text, $timing, $this->time->now());
		if ($organizer !== null) {
			$this->builder->setAttendees($vcalendar->VEVENT, $guests, $organizer['email'], $organizer['displayName']);
		}
		$this->guestChanges?->apply($vcalendar->VEVENT, array_intersect_key($arguments, ['attendees' => true, 'external_guests' => true, 'send_invitations' => true]), $userId);
		\OCA\Mcp\Modules\Calendar\Composing\EventAlarms::apply($vcalendar->VEVENT, $arguments);
		\OCA\Mcp\Modules\Calendar\Composing\EventAvailability::apply($vcalendar->VEVENT, $arguments);
		$this->series->apply($arguments, $userId, $vcalendar, $timing);
		$notify = (bool)($arguments['send_invitations'] ?? false);
		$this->capacity->assertWritable($userId, $vcalendar->serialize(), null, array_values(array_unique([$calendar->ownerPrincipal, 'principals/users/' . $userId])), $notify);
		return new \OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite($calendar, null, null, $vcalendar, function () use ($calendar, $uid, $uri, $vcalendar, $notify, $userId, $timing, $arguments): array {
			$map = fn ($written, $row): array => $this->mapper->toItem($written->VEVENT, $timing->start, $timing->end, $calendar, Classification::FULL)
				+ ['etag' => $row['etag'], 'scheduling' => $this->scheduling->report($notify, $written, '', null, array_key_exists('external_guests', $arguments) ? $userId : null)]
				+ \OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan::receipt($written);
			if (array_key_exists('alarms', $arguments)) {
				return \OCA\Mcp\Modules\Calendar\Writing\AlarmReceipt::dispatch($vcalendar, null, $this->events,
					fn () => $this->dav->put($userId, $calendar->uri, $uri, $vcalendar->serialize(), $notify),
					fn () => $this->store->object($calendar->id, $uri),
					$map,
				);
			}
			$this->dav->put($userId, $calendar->uri, $uri, $vcalendar->serialize(), $notify);
			// The ETag comes from the re-read: Sabre omits it in the response once a plugin has
			// rewritten the data (sabre/dav/lib/DAV/CorePlugin.php:428-518).
			$row = $this->store->object($calendar->id, $uri)
				?? throw new \RuntimeException(CalendarMessages::DAV_FAILURE);
			$written = $this->events->parse($row['data']) ?? throw new \RuntimeException(CalendarMessages::DAV_FAILURE);
			return SchemaBuilder::result($map($written, $row));
		});
	}
}
