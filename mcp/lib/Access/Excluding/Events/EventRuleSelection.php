<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Lossless request to re-open a selected native event; no identity in this DTO proves authorization. */
interface EventRuleSelection {
	/** @return string Code-defined granularity, series or occurrence. */
	public function family(): string;

	/** @return PersonalEventSelection Exact native object and validated query, retained by occurrence wrappers. */
	public function baseSelection(): PersonalEventSelection;
}
