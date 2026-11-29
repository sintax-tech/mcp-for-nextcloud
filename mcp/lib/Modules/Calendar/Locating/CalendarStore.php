<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use DateTimeImmutable;

/**
 * Storage port for CalDAV calendars and calendar objects.
 *
 * Implementations translate 1:1 to the Nextcloud CalDAV backend and hold no business rules:
 * visibility, ACL, classification, trash and conflict handling live in the tested classes.
 *
 * A negative calendar id addresses the subscription whose id is its absolute value: subscriptions number their ids
 * apart from calendars, and the server keeps a subscription's cached events among the calendar objects under its
 * own calendar type.
 */
interface CalendarStore extends \OCA\Mcp\Platform\Dav\CalDavObjects {
	/**
	 * Lists the calendars owned by or shared with a principal.
	 *
	 * @param string $principalUri e.g. "principals/users/alice"
	 * @return list<array{id:int, uri:string, displayName:string, ownerPrincipal:string, readOnly:bool, components:list<string>, deleted:bool}> the calendars of the principal, owned and shared, as backend rows
	 */
	public function calendarsForPrincipal(string $principalUri): array;

	/**
	 * Lists the subscriptions (external iCalendar feeds) of a principal, whose events the server caches.
	 *
	 * @param string $principalUri e.g. "principals/users/alice"
	 * @return list<array{id:int, uri:string, displayName:string}> the subscriptions of the principal, as backend rows
	 */
	public function subscriptionsForPrincipal(string $principalUri): array;

	/**
	 * Returns the object URIs with a VEVENT overlapping the time range.
	 *
	 * @param int $calendarId backend calendar id
	 * @param DateTimeImmutable $from inclusive start
	 * @param DateTimeImmutable $to exclusive end
	 * @return list<string> URIs of the event objects that overlap the window
	 */
	public function eventUrisInRange(int $calendarId, DateTimeImmutable $from, DateTimeImmutable $to): array;

	/**
	 * Loads several live (not trashed) objects of one calendar.
	 *
	 * @param int $calendarId backend calendar id
	 * @param list<string> $uris object URIs
	 * @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> the rows of those URIs that still exist
	 */
	public function objects(int $calendarId, array $uris): array;

	/**
	 * Loads one object by URI, including a trashed one (flagged by "deleted").
	 *
	 * @param int $calendarId backend calendar id
	 * @param string $uri object URI
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool}|null the row, or null when no live object has that URI
	 */
	public function object(int $calendarId, string $uri): ?array;

	/**
	 * Finds the live object holding a UID in one calendar, of one component only: the event tools never reach a task
	 * of a calendar that holds both, nor the task tools an event, since each answers to the scope of its own module.
	 *
	 * @param int $calendarId backend calendar id
	 * @param string $uid iCalendar UID
	 * @param string $component VEVENT or VTODO, the component type the object is stored with
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool}|null null also for an object of another
	 *     component, exactly as for a UID that does not exist
	 */
	public function objectByUid(int $calendarId, string $uid, string $component): ?array;

	/**
	 * Lists the sharees of a calendar.
	 *
	 * @param int $calendarId backend calendar id
	 * @return list<array{principal:string, readOnly:bool}> principal is "principals/users/<uid>" or "principals/groups/<gid>"
	 */
	public function sharesOf(int $calendarId): array;
}
