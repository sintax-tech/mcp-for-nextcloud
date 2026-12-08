<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

/** Read-only native admission before a preview promises a calendar object can be written. */
interface RecurrenceCapacity {
	/**
	 * @param string $actor Explicit authenticated MCP actor UID; never inferred from the scheduling principals.
	 * @param string $calendarData Proposed serialized object, never mutated by the reader.
	 * @param string|null $before Stored object for native scheduling comparison, or null on create.
	 * @param list<string> $principals Calendar owner and actor principal URIs; order does not identify the actor.
	 * @param bool $notify Whether the confirmed call would enable native scheduling.
	 * @return void The running pin can index this object and read significant outgoing invitation messages.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Clear refusal on overflow, unavailable on any other native read failure.
	 */
	public function assertWritable(string $actor, string $calendarData, ?string $before = null, array $principals = [], bool $notify = false): void;
}
