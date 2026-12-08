<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Internal typed local result; the common participant validates its exact action and complete delta before storage. */
final readonly class EventRuleChange {
	/** @param string $action Closed EventRulePayload action, never a user-supplied dispatch name.
	 * @param string|null $raw Desired complete document or actual key absence.
	 */
	public function __construct(public string $action, public ?string $raw) {}
}
