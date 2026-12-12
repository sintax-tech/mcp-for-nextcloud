<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

/** A module that renders its own write plans as Markdown for the person who confirms them. */
interface RendersPlans {
	/**
	 * Render from the supplied plan without side effects. A confirmation card may render it again.
	 *
	 * @param string $tool tool name
	 * @param array<string, mixed> $plan the plan returned by preview()
	 * @return string|null Markdown body (no title, no warnings, no footer), or null to use the generic body
	 */
	public function renderPlan(string $tool, array $plan): ?string;
}
