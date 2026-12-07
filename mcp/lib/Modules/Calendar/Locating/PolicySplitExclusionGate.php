<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;

/**
 * The split gate over the active item protections, with the whole-series criterion of EventRepository::forChange(): a
 * series is never split while the series itself or any of its occurrences, before or after the cut, is protected for
 * the actor. Nothing is compared by time zone or projected from a protected series, so neither its guests nor its
 * identities can reach a preview. The refusal is the generic not-found answer, naming no rule, identity or count. A
 * series with a protected occurrence is split in the Calendar app.
 */
final class PolicySplitExclusionGate implements SplitExclusionGate {
	/** {@inheritDoc} */
	public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid): void {
		if ($policy->excludesSeries($actorId, $ownerId, $uid) || $policy->applicableOccurrenceIds($actorId, $ownerId, $uid) !== []) {
			throw CalendarException::notFound();
		}
	}
}
