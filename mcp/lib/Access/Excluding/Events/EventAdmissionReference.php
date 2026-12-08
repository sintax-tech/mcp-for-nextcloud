<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Db\IdentityKey;

/** Intentionally issued administrative occurrence admission; distinct from every private mark and receipt. */
final readonly class EventAdmissionReference {
	/** @param string $ref Opaque distinct namespace, never a content-derived hash or a mark/receipt ID.
	 * @param string $owner Session issuer/revoker, not necessarily the common rule's native owner.
	 * @param EventRuleIdentity $identity Native-admitted occurrence with an administrative base.
	 * @param int $createdAt Issuance clock; lifetime uses the existing receipt TTL.
	 * @throws InvalidArgumentException For any invalid reference or non-administrative occurrence.
	 */
	public function __construct(public string $ref, public string $owner, public EventRuleIdentity $identity, public int $createdAt) {
		IdentityKey::user($owner);
		if (preg_match('/^event-admission:[0-9a-f]{32}$/D', $ref) !== 1 || $createdAt < 0 || $identity->family() !== 'occurrence'
			|| !in_array($identity->baseIdentity()->kind, [EventExclusionIdentity::ADMIN_GLOBAL, EventExclusionIdentity::ADMIN_OWNER], true)) {
			throw new InvalidArgumentException('Invalid event admission reference');
		}
	}
}
