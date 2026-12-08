<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Native selection pointers and typed original RID only; this value does not prove session, ACL or policy admission. */
final readonly class PersonalOccurrenceSelection implements EventRuleSelection {
	/**
	 * @param PersonalEventSelection $event exact native calendar/object/UID and validated N5 query to re-open
	 * @param OccurrenceRecurrenceId $rid original RID to confirm using native expansion, never a moved DTSTART
	 */
	public function __construct(public PersonalEventSelection $event, public OccurrenceRecurrenceId $rid) {}

	/** @return string exact granularity for the closed code registry */
	public function family(): string { return 'occurrence'; }

	/** @return PersonalEventSelection shared native locator, retained without copying its fields or asserting access */
	public function baseSelection(): PersonalEventSelection { return $this->event; }
}
