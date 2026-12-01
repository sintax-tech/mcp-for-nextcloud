<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

/** Code switch for collection exclusions after the joint enforcement composition. */
final class CollectionExclusionActivation {
	/** @param bool $active Composed activation state; tests may explicitly close the barrier. */
	public function __construct(private bool $active = true) {}

	/** @return bool Whether the complete enforcement boundary is proven and activated in code. */
	public function isActive(): bool { return $this->active; }
}
