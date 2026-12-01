<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

/** Code barrier: no administrative rules until all content consumers enforce them. */
final class CollectionExclusionActivation {
	/** @param bool $active Code-defined proof state; only tests override the shipped false value. */
	public function __construct(private bool $active = false) {}

	/** @return bool Whether the complete enforcement boundary is proven and activated in code. */
	public function isActive(): bool { return $this->active; }
}
