<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Events\PersonalEventPointer;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Native Calendar reading for the owner's occurrence picker and list (UI-SC, N5). Declared here; the Calendar module
 * implements it in its Integration folder and binds it through its Registration (EX-2c). The series is reopened by its
 * exact object (ACL, CLASS, UID) and expanded in its native time zone by the shared expander, paged on the same loop
 * (offset + limit + 1, no foreign page materialized). Every occurrence keeps its ORIGINAL recurrence id, also for a
 * moved override. No owner, ORGANIZER or client context leaves the server, and no MCP scope, grant or exclusion filter
 * applies; the implementation checks $actorId against the enabled session. An indeterminate read is never an empty page.
 */
interface PersonalOccurrenceCandidates {
	/**
	 * Occurrences of one series the owner chose, within the selection's query (window up to 90 days, page up to 10000,
	 * page size up to 50).
	 *
	 * @param string $actorId session owner
	 * @param PersonalEventSelection $selection the exact series and its bounded query (EX-2b)
	 * @return array{items: list<array{selection: \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection, title: string, start: string, end: string, allDay: bool}>, page: int, pageSize: int, hasMore: bool}
	 *         start and end in ISO-8601 with offset, or civil dates (YYYY-MM-DD) when allDay; the recurrence id only
	 *         inside selection; page and pageSize echo the query
	 * @throws InvalidArgumentException for a series the session cannot read, answered like a missing one
	 * @throws PolicyUnavailable when the source cannot be read or the answer is indeterminate
	 */
	public function page(string $actorId, PersonalEventSelection $selection): array;

	/**
	 * Titles of the owner's own occurrence marks, read again by the exact pointer kept with each mark and its original
	 * recurrence id; never called by an administrative route. The lookup never assumes a window centred on the
	 * recurrence id that would hide a moved override. A null or stale pointer, a diverging UID or a recurrence id no
	 * longer in the series is available false without a title, and the mark stays valid. The answer has exactly the
	 * keys asked.
	 *
	 * @param string $actorId session owner
	 * @param array<string, array{uid: string, rid: OccurrenceRecurrenceId, pointer: ?PersonalEventPointer}> $marks at
	 *        most 50, by mark id
	 * @return array<string, array{available: bool, title?: string, calendarName?: string}> by mark id; title present
	 *         only when available
	 * @throws InvalidArgumentException for more than 50 marks or an empty mark id
	 * @throws PolicyUnavailable when the answer cannot be determined
	 */
	public function describe(string $actorId, array $marks): array;
}
