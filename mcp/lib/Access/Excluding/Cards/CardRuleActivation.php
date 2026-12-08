<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

/** Code switch for card exclusions after the joint enforcement composition. */
final class CardRuleActivation {
	/** @param bool $active Composed activation state; tests may explicitly close the barrier. */
	public function __construct(private bool $active = true) {}

	/** @return bool Whether all consumer boundaries are proven and enabled together. */
	public function isActive(): bool { return $this->active; }
}
