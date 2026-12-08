<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Moving;

use Sabre\VObject\Component\VCalendar;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;

/**
 * Moves an event between two calendars the user can write, keeping its UID and object URI.
 *
 * Move stays within one owner; transfer crosses owners. Both refuse to overwrite.
 *
 * The MOVE goes through the CalDAV pipeline with `Overwrite: F` and `If-Match`, so the destination
 * calendar's ACL decides, the CalDavBackend keeps the object id and fires its own events, and the
 * sync tokens of both sides advance. Neither mode ever schedules a message: the Sabre schedule
 * plugin returns early on a MOVE (sabre/dav/lib/CalDAV/Schedule/Plugin.php:371-377) and nothing
 * listens to `afterMove`, which is also how the Calendar app moves an event
 * (`src/store/calendarObjects.js:43-65`).
 */
class EventRelocator {
	/**
	 * @param ScopedCalendarAccess $access the calendars the tools may reach: native visibility and ACL, narrowed by the resource scope
	 * @param CalendarStore $store calendar storage port, used to confirm the move landed
	 * @param CalendarDav $dav the official write pipeline
	 * @param EventRepository $events event lookup with classification and ETag checks
	 */
	public function __construct(
		private ScopedCalendarAccess $access,
		private CalendarStore $store,
		private CalendarDav $dav,
		private EventRepository $events,
	) {}

	/**
	 * Validates both sides and prepares the same MOVE for a move and for a transfer, without dispatching it.
	 *
	 * @param string $userId acting user
	 * @param string $sourcePath source calendar path
	 * @param string $uid event UID
	 * @param string $targetPath target calendar path
	 * @param string|null $etag expected ETag
	 * @param bool $crossOwner true for transfer (owners must differ), false for move (same owner)
	 * @return PreparedCalendarWrite the MOVE, whose dispatch answers {uid, etag, from, to, participantsNotified, note}, etag being the one the event has in the target calendar
	 * @throws CalendarException when a calendar is not writable, the mode does not match the owners,
	 *                           the event is protected or changed, the target already has it,
	 *                           or a transfer would carry the guests to another owner
	 */
	public function prepare(string $userId, string $sourcePath, string $uid, string $targetPath, ?string $etag, bool $crossOwner): PreparedCalendarWrite {
		$source = $this->access->resolveWritable($userId, $sourcePath);
		$target = $this->access->resolveWritable($userId, $targetPath);
		if ($source->id === $target->id) {
			throw CalendarException::conflict(CalendarMessages::conflictSameCalendar());
		}
		$sameOwner = $source->ownerPrincipal === $target->ownerPrincipal;
		if (!$crossOwner && !$sameOwner) {
			throw CalendarException::blocked(CalendarMessages::moveNeedsTransfer());
		}
		if ($crossOwner && $sameOwner) {
			throw CalendarException::blocked(CalendarMessages::transferNeedsMove());
		}
		$policy = $this->events->policySnapshot();
		$this->events->assertAdmitted($source, $uid, $userId, snapshot: $policy);
		$this->events->assertAdmitted($target, $uid, $userId, snapshot: $policy);
		$stored = $this->events->forChange($source, $uid, $userId, $etag, snapshot: $policy);
		if ($crossOwner && $this->hasAttendees($stored->vcalendar)) {
			throw CalendarException::blocked(CalendarMessages::transferWithAttendees());
		}
		$this->events->assertFree($target, $uid, $stored->uri);
		return new PreparedCalendarWrite($source, $target, $stored, $stored->vcalendar, function () use ($userId, $source, $target, $stored, $uid): array {
			$this->dav->move($userId, $source->uri, $stored->uri, $target->uri, $stored->etag);
			// Tree::move falls back to copy plus delete when the target declines moveInto
			// (sabre/dav/lib/DAV/Tree.php:163-187), and that fallback swallows exceptions
			// (apps/dav/lib/CalDAV/Calendar.php:416-432), so the 201 alone proves nothing.
			$moved = $this->store->objectByUid($target->id, $uid, 'VEVENT');
			if ($moved === null || $this->store->objectByUid($source->id, $uid, 'VEVENT') !== null) {
				throw new \RuntimeException(CalendarMessages::moveNotConfirmed());
			}
			return [
				'uid' => $uid,
				'etag' => $moved['etag'],
				'from' => $source->path,
				'to' => $target->path,
				'participantsNotified' => false,
				'note' => CalendarMessages::participantsNotNotified(),
			];
		});
	}

	/**
	 * @param VCalendar $calendar series including every detached override
	 * @return bool whether the event carries any guest at all
	 */
	private function hasAttendees(VCalendar $calendar): bool {
		foreach ($calendar->select('VEVENT') as $event) {
			if (count($event->select('ATTENDEE')) > 0) { return true; }
		}
		return false;
	}
}
