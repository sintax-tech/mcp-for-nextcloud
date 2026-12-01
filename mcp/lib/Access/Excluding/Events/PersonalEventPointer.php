<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Db\IdentityKey;

/** Owner-only locator metadata; neither identity, authorization nor a fallback search request. */
final readonly class PersonalEventPointer {
	/** @param string $calendarUri Exact native collection in the session home. @param string $objectUri Exact native object.
	 * @throws \InvalidArgumentException For invalid opaque bytes; native path/ACL validation still applies on every GET.
	 */
	public function __construct(public string $calendarUri, public string $objectUri) {
		IdentityKey::checked($calendarUri);
		IdentityKey::checked($objectUri);
	}
}
