<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Code switch for event and occurrence exclusions after the joint enforcement composition. */
final class EventRuleActivation {
	/** @param bool $active Composed activation state; tests may explicitly close the barrier. */
	public function __construct(private bool $active = true) {}

	/** @return bool Whether all consumer boundaries are proven and enabled together. */
	public function isActive(): bool { return $this->active; }
}
