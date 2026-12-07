<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use Throwable;

/**
 * The split gate over the active item protections. A protected series is never split. A protected occurrence may stay
 * only where the split leaves it untouched, in the old series: each applicable original identity needs the native proof
 * that it does not migrate, and a migration, an undecidable identity or a failing proof refuse. Every refusal is the
 * generic not-found answer, naming no rule, identity or count. Without applicable rules nothing is enumerated.
 */
final class PolicySplitExclusionGate implements SplitExclusionGate {
	/** {@inheritDoc} */
	public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid, Closure $wouldMigrate): void {
		if ($policy->excludesSeries($actorId, $ownerId, $uid)) { throw CalendarException::notFound(); }
		foreach ($policy->applicableOccurrenceIds($actorId, $ownerId, $uid) as $rid) {
			try {
				$migrates = $wouldMigrate($rid->type(), $rid->value());
			} catch (Throwable) {
				// A native proof error can carry private recurrence data: never its chain, message or count.
				throw CalendarException::notFound();
			}
			if ($migrates !== false) { throw CalendarException::notFound(); }
		}
	}
}
