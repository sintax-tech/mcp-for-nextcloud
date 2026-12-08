<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Pure occurrence denial, delegating every actor/owner/UID rule to the shared event matcher. */
final class OccurrenceExclusionMatcher {
	/**
	 * @param list<OccurrenceExclusionIdentity> $rules complete successfully loaded rules
	 * @param string $actorId authenticated operation actor
	 * @param string $ownerId current native owner
	 * @param string $uid exact native UID
	 * @param OccurrenceRecurrenceId $rid original native RID, never the moved occurrence DTSTART
	 * @return bool a matching denial; false still requires native ACL, grants and other policy gates
	 * @throws PolicyUnavailable on any malformed rule or query identity, with no early partial result
	 */
	public function excludes(array $rules, string $actorId, string $ownerId, string $uid, OccurrenceRecurrenceId $rid): bool {
		if (!array_is_list($rules)) throw new PolicyUnavailable('Occurrence exclusion policy unavailable');
		foreach ($rules as $rule) {
			if (!$rule instanceof OccurrenceExclusionIdentity) throw new PolicyUnavailable('Occurrence exclusion policy unavailable');
		}
		$matcher = new EventExclusionMatcher();
		// Validate the complete query identity even when there are no rules or no matching RID.
		$matcher->excludes([], $actorId, $ownerId, $uid);
		foreach ($rules as $rule) {
			if ($rule->rid->key() === $rid->key() && $matcher->excludes([$rule->event], $actorId, $ownerId, $uid)) return true;
		}
		return false;
	}
}
