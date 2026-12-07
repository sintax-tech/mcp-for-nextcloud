<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;

/**
 * Administrative and personal exclusions of a series that would be split. It must finish before the split projects a
 * new UID, counts or invitations: a protected occurrence that would move to the new series blocks the split, and a new
 * UID never escapes a rule written for the original one.
 */
interface SplitExclusionGate {
	/**
	 * @param EventRuleSnapshot $policy Complete snapshot of this operation, read once and reused for loading the series.
	 * @param string $actorId Authenticated operation actor.
	 * @param string $ownerId Current native owner of the original series.
	 * @param string $uid Original exact UID, before any new identity exists.
	 * @param Closure(string, string): ?bool $wouldMigrate Native proof for one typed original identity (`date` with
	 *                                                     `Ymd`, or `instant` with `Ymd\THis\Z`): false when the occurrence stays untouched in the old series,
	 *                                                     true when it moves to the new one, null when it cannot be decided.
	 * @return void The split may go on.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Generic not-found refusal, naming no rule, identity or count.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the exclusions cannot be evaluated safely.
	 */
	public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid, Closure $wouldMigrate): void;
}
