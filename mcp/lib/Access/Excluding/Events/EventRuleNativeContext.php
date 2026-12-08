<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Db\IdentityKey;

/** Internal facts prepared natively before the mutex; never serialize them to admin, receipt or logs. */
final readonly class EventRuleNativeContext {
	/** @param string $actorId Enabled session actor. @param string $ownerId Native owner even for a shared scheduling event.
	 * @param string $uid Fresh original event UID. @param OccurrenceRecurrenceId|null $rid Validated original typed RID; null for series.
	 * @param bool $scheduled Native ORGANIZER classification; never supplied by an HTTP client.
	 * @throws \InvalidArgumentException For invalid identities; constructing this value does not prove a native read.
	 */
	public function __construct(public string $actorId, public string $ownerId, public string $uid,
		public ?OccurrenceRecurrenceId $rid, public bool $scheduled) {
		IdentityKey::user($actorId);
		IdentityKey::user($ownerId);
		EventExclusionIdentity::personal($actorId, $uid);
	}

	/** @return string Existing personal identity key, independent of owner, classification or selection pointer. */
	public function key(): string {
		$base = EventExclusionIdentity::personal($this->actorId, $this->uid);
		return $this->rid === null ? $base->key() : (new OccurrenceExclusionIdentity($base, $this->rid))->key();
	}
}
