<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Code barrier until every event/occurrence consumer enforces both exclusion layers. */
final class EventRuleActivation {
	/** @param bool $active Proven code state; only tests override the shipped false value. */
	public function __construct(private bool $active = false) {}

	/** @return bool Whether all consumer boundaries are proven and enabled together. */
	public function isActive(): bool { return $this->active; }
}
