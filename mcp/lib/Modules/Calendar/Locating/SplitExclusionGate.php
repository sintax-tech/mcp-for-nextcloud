<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;

/**
 * Administrative and personal exclusions of a series that would be split. It must finish before the series is read and
 * before any UID, count, invitation or index is projected, so a new UID never escapes a rule written for the original one
 * and no protected occurrence reaches a preview.
 */
interface SplitExclusionGate {
	/**
	 * @param EventRuleSnapshot $policy Complete snapshot of this operation, read once and reused for loading the series.
	 * @param string $actorId Authenticated operation actor.
	 * @param string $ownerId Current native owner of the original series.
	 * @param string $uid Original exact UID, before any new identity exists.
	 * @return void The split may go on.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Generic not-found refusal, naming no rule, identity or count.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the exclusions cannot be evaluated safely.
	 */
	public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid): void;
}
