<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

/** The invitation messages the running server's scheduling broker would compute for one change, without sending any. */
interface InvitationForecast {
	/**
	 * @param string $actor Explicit authenticated MCP actor UID; never inferred from the principals.
	 * @param list<string> $principals Calendar owner and actor principal URIs.
	 * @param string $after Proposed serialized object.
	 * @param string|null $before Stored serialized object, or null when the object would be created.
	 * @return list<array{uid:string, method:string, sender:string, recipient:string, instances:list<string>, significantChange:bool}> One entry per native message, never its raw ICS; `instances` holds `series` for the master and the original identity of each override.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Unavailable when the native broker cannot be read.
	 */
	public function messages(string $actor, array $principals, string $after, ?string $before): array;
}
