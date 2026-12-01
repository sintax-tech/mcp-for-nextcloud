<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalEventQuery;

/**
 * Native Calendar reading for the owner's event picker (UI-SC, N5). Declared here; the Calendar module implements it
 * in its Integration folder and binds it through its Registration (EX-2b). One row per event or series UID, never one
 * per occurrence. Content is searched in ONE collection the session reads, with the query's limit and offset at the
 * source; hasMore only says another page may exist, with no guaranteed total. No MCP scope, grant or exclusion filter;
 * the implementation checks $actorId against the enabled session. A native failure is thrown, never an empty page.
 */
interface PersonalEventCandidates {
	/**
	 * VEVENT collections the session reads, for the picker's calendar choice.
	 *
	 * @param string $actorId session owner
	 * @param string|null $cursor opaque cursor of the previous page, null for the first page
	 * @return array{items: list<array{calendarUri:string, name:string}>, nextCursor:?string} at most 50 collections
	 * @throws \Throwable when Calendar cannot be read
	 */
	public function calendars(string $actorId, ?string $cursor): array;

	/**
	 * Events of one collection the session reads, searched natively within the query's window.
	 *
	 * @param string $actorId session owner
	 * @param string $calendarUri collection chosen from calendars()
	 * @param PersonalEventQuery $query bounded window, page, page size and search (EX-2b)
	 * @return array{items: list<array{uid:string, objectUri:string, title:string, start:string, recurring:bool}>, hasMore:bool} start in ISO-8601 and objectUri for the owner only; calendarUri+objectUri+uid+query build the exact PersonalEventSelection (EX-2b)
	 * @throws InvalidArgumentException for a collection the session cannot read, answered like a missing one
	 * @throws \Throwable when Calendar cannot be read
	 */
	public function page(string $actorId, string $calendarUri, PersonalEventQuery $query): array;

	/**
	 * Titles of the owner's own marked events, read again for the owner's list; never called by an administrative route.
	 *
	 * @param string $actorId session owner
	 * @param list<string> $uids at most 50 UIDs from the owner's own marks
	 * @return array<string, array{title:string, calendarName:string}> by UID; a missing or unreadable event is absent
	 * @throws \Throwable when Calendar cannot be read
	 */
	public function describe(string $actorId, array $uids): array;
}
