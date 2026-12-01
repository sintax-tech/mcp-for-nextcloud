<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Db\IdentityKey;

/** A series-wide deny identity, independent of calendar/path, organizer inference or recurrence instances. */
final readonly class EventExclusionIdentity implements EventRuleIdentity {
	public const PERSONAL = 'personal.uid';
	public const ADMIN_GLOBAL = 'admin.uid';
	public const ADMIN_OWNER = 'admin.owner_uid';

	/**
	 * @param string $kind One factory-selected policy layer and subject type.
	 * @param string|null $subjectId Exact actor for personal, exact native owner for common admin, null for global admin.
	 * @param string $uid Exact iCalendar UID, without lowercasing, trimming or a native content lookup.
	 * @throws InvalidArgumentException For an invalid identity; the error never echoes its bytes.
	 */
	private function __construct(public string $kind, public ?string $subjectId, public string $uid) {
		IdentityKey::checked($uid);
		if ($subjectId !== null) { IdentityKey::user($subjectId); }
	}

	/**
	 * ORGANIZER is deliberately not an input: a personal rule always belongs only to the signed-in actor.
	 * @param string $actorId Session actor supplied by the personal adapter, never a requested foreign UID.
	 * @param string $uid Event/series UID obtained by an actor-authorized native selection.
	 * @return self Exact actor+UID identity, with no administrative promotion.
	 */
	public static function personal(string $actorId, string $uid): self {
		return new self(self::PERSONAL, $actorId, $uid);
	}

	/**
	 * Input is an explicit administrative declaration supplied by the owner, not a read of another user's event.
	 * @param string $type Exactly scheduled (with ORGANIZER) or common (without ORGANIZER).
	 * @param string $uid Owner-supplied exact UID; validation does not confirm native existence.
	 * @param string|null $ownerId Required only for common; scheduled has no owner dimension.
	 * @return self Administrative scope distinct from every personal identity with identical bytes.
	 * @throws InvalidArgumentException On unknown type, missing common owner or a scheduled owner dimension.
	 */
	public static function administrative(string $type, string $uid, ?string $ownerId): self {
		if ($type === 'scheduled' && $ownerId === null) { return new self(self::ADMIN_GLOBAL, null, $uid); }
		if ($type === 'common' && $ownerId !== null) { return new self(self::ADMIN_OWNER, $ownerId, $uid); }
		throw new InvalidArgumentException('Invalid administrative event identity');
	}

	/** @return string Type-separated digest of exact bytes; validated subject/UID cannot contain the NUL separator. */
	public function key(): string {
		return hash('sha256', "event-exclusion\0" . $this->kind . "\0" . ($this->subjectId ?? '') . "\0" . $this->uid);
	}

	/** @return string Series-wide granularity; occurrences wrap this identity rather than changing it. */
	public function family(): string { return 'series'; }

	/** @return self Exact layer and UID, without stripping data from an occurrence wrapper. */
	public function baseIdentity(): self { return $this; }
}
