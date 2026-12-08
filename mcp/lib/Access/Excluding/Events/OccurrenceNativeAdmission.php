<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** EX-2c's native admission, independent of the shared local policy transaction and public reference service. */
interface OccurrenceNativeAdmission {
	/**
	 * Outside the mutex: revalidate the session actor and exact native object/UID/RID with native ACL and N5.
	 * Derive ORGANIZER and the common event's native owner from that object, never from client claims.
	 * @param string $actorId Signed-in owner of the intentional reference request, checked against the native session.
	 * @param EventRuleSelection $selection An occurrence wrapper retaining the exact object and original typed RID.
	 * @return EventRuleIdentity An occurrence identity whose base is ADMIN_GLOBAL or ADMIN_OWNER, never PERSONAL.
	 * @throws \InvalidArgumentException For missing, unreadable, mismatching or unsupported selections, uniformly.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable If native admission cannot be determined safely.
	 */
	public function admit(string $actorId, EventRuleSelection $selection): EventRuleIdentity;
}
