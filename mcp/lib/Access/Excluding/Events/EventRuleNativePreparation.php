<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Fresh native facts outside the mutex, shared by personal mark admission and status preparation. */
interface EventRuleNativePreparation {
	/** @return string Exact code binding 'series' or 'occurrence', with no fallback for unknown/duplicate families. */
	public function family(): string;

	/** @param string $actorId Enabled session actor. @param EventRuleSelection $selection Exact selected native source and N5 window/RID.
	 * @return EventRuleNativeContext Fresh native owner, UID, classification and original typed RID; never client-derived facts.
	 * @throws \InvalidArgumentException For an unavailable/foreign/mismatching selection.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Indeterminate native admission without private exception chains.
	 */
	public function prepare(string $actorId, EventRuleSelection $selection): EventRuleNativeContext;
}
