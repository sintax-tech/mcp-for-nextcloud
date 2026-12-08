<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Editing\OccurrencePolicy;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, StoredEvent};

/** Cancellation has independent denied-by-default authority; it never borrows the occurrence-edit permission. */
final class OccurrenceCancellationPolicy {
	/** New literal operation; existing deletion or Full snapshots never imply it. */
	public const OPERATION = 'occurrence.delete';

	/** @param GrantPolicy $grants Current MCP grants. @param OccurrencePolicy $roles Existing organizer/guest identity rules, without its edit-grant path. */
	public function __construct(private GrantPolicy $grants, private OccurrencePolicy $roles) {}

	/** @param string $actor Authenticated actor. @return void Every required operation is checked before parsing the selector. @throws CalendarException When any grant is absent. */
	public function requireGrants(string $actor): void {
		foreach (['delete', 'recurrence', self::OPERATION] as $operation) {
			if (!$this->grants->granted($actor, 'calendar', $operation)) {
				throw CalendarException::blocked(ArgumentGrants::message('recurrenceId', 'calendar.' . $operation));
			}
		}
	}

	/** @param StoredEvent $stored Fully admitted object. @param LocatedOccurrence $selected Original occurrence. @param string $actor Authenticated user. @return void Organizer authority, or no attendees anywhere in the object. @throws CalendarException When an attendee would cancel someone else's invitation. */
	public function requireRole(StoredEvent $stored, LocatedOccurrence $selected, string $actor): void {
		$this->roles->requireRole($stored, $selected, $actor, []);
	}
}
