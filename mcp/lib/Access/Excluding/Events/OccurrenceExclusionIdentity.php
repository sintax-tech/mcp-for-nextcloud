<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Adds a typed RID to the shared event identity without reinterpreting its actor/owner/UID scope. */
final readonly class OccurrenceExclusionIdentity implements EventRuleIdentity {
	/** @param EventExclusionIdentity $event exact series identity from the shared EX-2b codec @param OccurrenceRecurrenceId $rid original occurrence */
	public function __construct(public EventExclusionIdentity $event, public OccurrenceRecurrenceId $rid) {}

	/** @return string exact closed-registry granularity */
	public function family(): string { return 'occurrence'; }

	/** @return EventExclusionIdentity base policy scope without discarding the separately retained RID */
	public function baseIdentity(): EventExclusionIdentity { return $this->event; }

	/** @return string internal digest; administrative references are separate random rule IDs */
	public function key(): string {
		return hash('sha256', "occurrence-exclusion\0" . $this->event->key() . "\0" . $this->rid->key());
	}
}
