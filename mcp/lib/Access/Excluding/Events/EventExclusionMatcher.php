<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;

/** Pure deny predicate shared by series and occurrence matching; it neither loads policy nor grants native access. */
final class EventExclusionMatcher {
	/**
	 * The caller still enforces grants, scopes, other exclusions and native ACL when this predicate returns false.
	 * @param list<EventExclusionIdentity> $rules Complete, successfully read identities, never a fallback after read failure.
	 * @param string $actorId Authenticated operation actor, independent of the calendar's native owner.
	 * @param string $ownerId Current native owner; moving paths/calendars alone does not change the UID predicate.
	 * @param string $uid Exact event UID, shared by the master and every occurrence of its series.
	 * @return bool Whether at least one valid rule denies this actor's access to this UID.
	 * @throws PolicyUnavailable For any malformed rule or unresolved identity; no partial decision is returned.
	 */
	public function excludes(array $rules, string $actorId, string $ownerId, string $uid): bool {
		try {
			IdentityKey::user($actorId);
			IdentityKey::user($ownerId);
			IdentityKey::checked($uid);
			if (!array_is_list($rules)) { throw new InvalidArgumentException(); }
			foreach ($rules as $rule) {
				if (!$rule instanceof EventExclusionIdentity) { throw new InvalidArgumentException(); }
			}
		} catch (InvalidArgumentException) { throw new PolicyUnavailable('Event exclusion policy unavailable'); }
		foreach ($rules as $rule) {
			if ($rule->uid !== $uid) { continue; }
			if ($rule->kind === EventExclusionIdentity::ADMIN_GLOBAL
				|| $rule->kind === EventExclusionIdentity::PERSONAL && $rule->subjectId === $actorId
				|| $rule->kind === EventExclusionIdentity::ADMIN_OWNER && $rule->subjectId === $ownerId) {
				return true;
			}
		}
		return false;
	}
}
