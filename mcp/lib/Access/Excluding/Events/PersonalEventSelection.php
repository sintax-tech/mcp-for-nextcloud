<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Db\IdentityKey;

/** Native selection pointers only: never accept owner, organizer, approval state or native content from the client. */
final readonly class PersonalEventSelection implements EventRuleSelection {
	/**
	 * @param string $calendarUri Exact URI in the signed-in actor's native calendar home.
	 * @param string $objectUri Exact URI of the selected native object, re-opened with ACL at admission time.
	 * @param string $uid Exact expected UID, checked against the freshly re-opened object.
	 * @param PersonalEventQuery $query Validated N5 window/page for the original native selection.
	 * @throws \InvalidArgumentException For invalid pointer bytes; no native existence is asserted here.
	 */
	public function __construct(public string $calendarUri, public string $objectUri, public string $uid, public PersonalEventQuery $query) {
		IdentityKey::checked($calendarUri);
		IdentityKey::checked($objectUri);
		IdentityKey::checked($uid);
	}

	/** @return string Series granularity; the occurrence DTO wraps this object and a typed RID. */
	public function family(): string { return 'series'; }

	/** @return self Exact lookup request, not an admitted rule. */
	public function baseSelection(): self { return $this; }
}
