<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Calendar\Approval;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Modules\Calendar\Scheduling\PlanWarnings;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;

/**
 * The plan of every public Calendar write, and the execution of the confirmed one.
 *
 * The registry calls {@see self::preview()} whenever a write arrives without `confirm: true` and
 * {@see self::execute()} when it arrives with it, so the confirmation is checked in exactly one place and
 * nowhere else. Nothing is stored: the server cannot prove the user said yes, it only refuses to write
 * before the AI asked. The ETag the plan returns is optional, and when it is sent the confirmed call is
 * refused when the event changed in between.
 */
final class CalendarDraftApproval {
	/**
	 * @param Scheduling $scheduling the invitation switch of the server, which the plan reports as imipEnabled
	 * @param EventBuilder $builder reads the timing of the event before and after the change
	 * @param SharedGuard $sharedGuard finds the calendars of somebody else the write touches
	 * @param PlanWarnings $warnings the collision, availability and sharing warnings of the plan
	 * @param UserTimezone|null $zones timezone of the account: the plan names it, so every time of it reads in the zone the user lives in
	 * @param GuestDisclosure|null $guests Optional participant classification from admitted native objects.
	 */
	public function __construct(private Scheduling $scheduling, private EventBuilder $builder, private SharedGuard $sharedGuard, private PlanWarnings $warnings, private ?UserTimezone $zones = null, private ?GuestDisclosure $guests = null) {}

	/**
	 * The plan of a write: what the event looks like now, what it would look like after, and what sending it
	 * would mean for the participants. Prepared but never dispatched, so no DAV call is written. Create, update,
	 * move and transfer also carry the scheduling warnings (collision, busy participants, calendars shared with
	 * them); they inform the user and never stop the confirmed call.
	 *
	 * @param string $name published name of the write tool, which the plan names as its action
	 * @param CalendarDraft $tool write handler
	 * @param array<string, mixed> $arguments MCP arguments, without confirm
	 * @param string $userId authenticated UID
	 * @return array<string, mixed> the plan, as the structured content of a non-error result
	 * @throws CalendarException when the write would be refused (ACL, calendar not found)
	 */
	public function preview(string $name, CalendarDraft $tool, array $arguments, string $userId): array {
		[$prepared, $shared] = $this->prepare($tool, $arguments, $userId);
		return \OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan::withWarnings(\OCA\Mcp\Modules\Calendar\Presentation\AlarmPlan::withWarnings(['requiresConfirmation' => true, 'message' => CalendarMessages::approvalPrompt()]
			+ $this->plan($name, $prepared, $arguments)
			+ ($this->guests?->plan($prepared, $userId, ($arguments['send_invitations'] ?? false) === true, array_key_exists('external_guests', $arguments), in_array($name, ['calendar_create_event', 'calendar_update_event'], true) && (array_key_exists('attendees', $arguments) || array_key_exists('external_guests', $arguments))) ?? [])
			+ ['timezone' => $this->zones?->forUser($userId)->getName()]
			+ ['shared' => $shared]
			+ ($this->warnings->applies($name) ? \OCA\Mcp\Modules\Calendar\Scheduling\SeriesWarnings::forWrite($this->warnings, $name, self::changed($prepared), $arguments, $userId) : [])));
	}

	/**
	 * The confirmed write. Prepared again here: grants, ACL, ownership, ETag (when sent) and If-Match are
	 * rechecked at dispatch time, so what runs is what the user approved rather than what it looked like then.
	 *
	 * @param CalendarDraft $tool write handler
	 * @param array<string, mixed> $arguments MCP arguments, with confirm
	 * @param string $userId authenticated UID
	 * @return array{content: list<array{type:string, text:string}>, isError?: bool} the write result
	 * @throws CalendarException when the write is refused (shared calendar not acknowledged, ETag changed, ACL)
	 */
	public function execute(CalendarDraft $tool, array $arguments, string $userId): array {
		[$prepared, $shared] = $this->prepare($tool, $arguments, $userId);
		if ($shared !== [] && ($arguments['confirm_shared'] ?? false) !== true) { throw CalendarException::blocked(CalendarMessages::approvalShared()); }
		$result = $prepared->dispatch();
		return $prepared->target === null ? $result : SchemaBuilder::result($result);
	}

	/**
	 * Prepares the write and reads who it would reach.
	 *
	 * The plan is built with confirm_shared forced on, so the shared calendars appear in it; the confirmed
	 * call still has to acknowledge them with the argument the user sees in the schema.
	 *
	 * @param CalendarDraft $tool write handler
	 * @param array<string, mixed> $arguments MCP arguments
	 * @param string $userId authenticated UID
	 * @return array{0: PreparedCalendarWrite, 1: list<array<string, mixed>>} the prepared write and the shared notices
	 * @throws CalendarException when the write would be refused
	 */
	private function prepare(CalendarDraft $tool, array $arguments, string $userId): array {
		$prepared = $tool->prepare(array_replace($arguments, ['confirm_shared' => true]), $userId);
		if (is_array($prepared)) { throw new \RuntimeException('Calendar write preparation failed'); }
		$shared = [];
		foreach (array_filter([$prepared->source, $prepared->target]) as $calendar) {
			if (($notice = $this->sharedGuard->confirm($calendar, $userId, [])) !== null) {
				$shared[] = json_decode($notice['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
			}
		}
		return [$prepared, $shared];
	}

	/**
	 * Builds the review payload from the prepared event change and its notification consequences.
	 *
	 * @param string $name registered Calendar write tool name
	 * @param PreparedCalendarWrite $prepared proposed source, target, and before/after event data
	 * @param array<string, mixed> $arguments validated write arguments used to describe scheduling
	 * @return array{action:string, calendar:array{id:int, uri:string, name:string, ownerId:string, ownerPrincipal:string, writable:bool, path:string}, destination:array{id:int, uri:string, name:string, ownerId:string, ownerPrincipal:string, writable:bool, path:string}|null, uid:string|null, etag:string|null, before:array{summary:string, location:string, description:string, start:string, end:string, allDay:bool, timeZone:string|null, attendees:list<string>, organizer:string|null, recurring:bool}|null, after:array{summary:string, location:string, description:string, start:string, end:string, allDay:bool, timeZone:string|null, attendees:list<string>, organizer:string|null, recurring:bool}|null, participants:array{current:list<string>, proposed:list<string>, added:list<string>, removed:list<string>, names:array<string, string>}, recoverable:bool, consequence:string|null, scheduling:array{requested:bool, imipEnabled:bool, participantsNotified:bool, message:string, proofScope:string}} review data shown before the user approves the write
	 * @throws CalendarException when event data has no master VEVENT
	 */
	private function plan(string $name, PreparedCalendarWrite $prepared, array $arguments): array {
		$before = $this->event($prepared->before?->vcalendar, $prepared->occurrence?->before);
		$after = $this->event($prepared->after, $prepared->occurrence?->after);
		$old = $before['attendees'] ?? [];
		$new = $after['attendees'] ?? [];
		$notify = ($arguments['send_invitations'] ?? false) === true;
		$moving = $prepared->target !== null;
		$deleting = $name === 'calendar_delete_event';
		$replyNote = \OCA\Mcp\Modules\Calendar\Presentation\OccurrencePlan::replyNote($prepared, $notify)
			?? \OCA\Mcp\Modules\Calendar\Presentation\CancellationPlan::schedulingNote($prepared, $notify);
		return ['action' => $name, 'calendar' => $prepared->source->toArray(), 'destination' => $prepared->target === null ? null : $prepared->target->toArray(),
			'uid' => $prepared->before === null ? null : (string)$prepared->before->master()?->UID,
			'etag' => $prepared->before?->etag, 'before' => $before, 'after' => $after,
			'participants' => ['current' => $old, 'proposed' => $new, 'added' => array_values(array_diff($new, $old)), 'removed' => array_values(array_diff($old, $new)),
				'names' => $this->names($prepared->before?->vcalendar, $prepared->after, $prepared->occurrence)],
			'recoverable' => $deleting, 'consequence' => $deleting ? CalendarMessages::previewTrash() : ($prepared->occurrence?->cancellation === null ? null : \OCA\Mcp\Modules\Calendar\Presentation\CancelOccurrenceMessages::consequence()),
			'scheduling' => ['requested' => $notify, 'imipEnabled' => $this->scheduling->imipEnabled(), 'participantsNotified' => false,
				'message' => $replyNote ?? ($moving ? CalendarMessages::participantsNotNotified() : ($notify ? ($deleting ? CalendarMessages::previewCancel() : CalendarMessages::previewInvitations()) : CalendarMessages::previewSuppressed())),
				'proofScope' => CalendarMessages::previewInvitationProof()]]
			+ \OCA\Mcp\Modules\Calendar\Presentation\AlarmPlan::extend($name, self::changed($prepared), $arguments)
			+ \OCA\Mcp\Modules\Calendar\Presentation\EventAvailabilityPlan::extend($prepared, $arguments)
			+ \OCA\Mcp\Modules\Calendar\Presentation\RecurrencePlan::extend($name, $prepared, $arguments)
			+ \OCA\Mcp\Modules\Calendar\Presentation\OccurrencePlan::extend($prepared)
			+ \OCA\Mcp\Modules\Calendar\Presentation\CancellationPlan::extend($prepared)
			+ \OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitPlan::extend($prepared, $this->scheduling->imipEnabled());
	}

	/**
	 * @param PreparedCalendarWrite $prepared prepared write
	 * @return PreparedCalendarWrite the write the requested fields change: for a split, the new series against the stored
	 *                               one, still carrying the split so its warnings and reminders follow the cut; any other write as it is
	 */
	private static function changed(PreparedCalendarWrite $prepared): PreparedCalendarWrite {
		return $prepared->split === null ? $prepared : new PreparedCalendarWrite($prepared->source, null, $prepared->before, $prepared->split->series,
			static fn (): array => throw new \LogicException('A series checked for warnings is never written'), null, $prepared->split, $prepared->externalGuests);
	}

	/**
	 * Reads the name each guest goes by (the CN of the ATTENDEE), so the plan can show a person instead of an address.
	 *
	 * @param VCalendar|null $before event as stored, or null when the write creates it
	 * @param VCalendar|null $after event as proposed
	 * @param OccurrenceWriteContext|null $selected Selected components only for an occurrence change.
	 * @return array<string, string> CN by lower-case address without the `mailto:` prefix; guests without a CN are left out
	 */
	private function names(?VCalendar $before, ?VCalendar $after, ?OccurrenceWriteContext $selected = null): array {
		$names = [];
		$events = $selected === null ? array_merge(array_values($before?->select('VEVENT') ?? []), array_values($after?->select('VEVENT') ?? [])) : [$selected->before, $selected->after];
		foreach ($events as $event) {
			foreach ($event->select('ATTENDEE') as $attendee) {
				$name = trim((string)($attendee['CN'] ?? ''));
				if ($name !== '') {
					$names[strtolower(preg_replace('/^mailto:/i', '', (string)$attendee) ?? '')] = VisibleText::markControls($name);
				}
			}
		}
		return $names;
	}

	/**
	 * Extracts the master or selected instance fields and the attendees needed to describe the proposed change.
	 *
	 * @param VCalendar|null $calendar event calendar, or null when the write creates a new event
	 * @param VEvent|null $selected Selected occurrence, or null for the published whole-event projection.
	 * @return array{summary:string, location:string, description:string, start:string, end:string, allDay:bool, timeZone:string|null, attendees:list<string>, organizer:string|null, recurring:bool}|null event details for the review payload
	 * @throws CalendarException when a calendar has no master VEVENT
	 */
	private function event(?VCalendar $calendar, ?VEvent $selected = null): ?array {
		if ($calendar === null) { return null; }
		$stored = new StoredEvent(0, '', '', $calendar);
		$master = $selected ?? $stored->master();
		if ($master === null) { throw CalendarException::notFound(); }
		$timing = $this->builder->timing($master);
		$attendees = [];
		// A whole-series preview includes override guests; an occurrence preview includes only its selected component.
		foreach ($selected === null ? $calendar->select('VEVENT') : [$selected] as $event) {
			foreach ($event->select('ATTENDEE') as $attendee) { $attendees[] = strtolower((string)$attendee); }
		}
		$attendees = array_values(array_unique($attendees)); sort($attendees);
		return ['summary' => VisibleText::markControls((string)$master->SUMMARY), 'location' => VisibleText::markControls((string)$master->LOCATION),
			'description' => VisibleText::markControls((string)$master->DESCRIPTION, multiline: true),
			'start' => $timing['start']->format($timing['allDay'] ? 'Y-m-d' : \DateTimeInterface::ATOM), 'end' => $timing['end']->format($timing['allDay'] ? 'Y-m-d' : \DateTimeInterface::ATOM),
			'allDay' => $timing['allDay'], 'timeZone' => $timing['timeZone']?->getName(), 'attendees' => $attendees,
			'organizer' => isset($master->ORGANIZER) ? (string)$master->ORGANIZER : null, 'recurring' => $stored->recurring()];
	}

}
