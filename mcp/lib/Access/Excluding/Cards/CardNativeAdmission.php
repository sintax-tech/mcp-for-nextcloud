<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

/** Official native Deck READ outside the policy mutex, bypassing only MCP filters for the owner's own protection UI. */
interface CardNativeAdmission {
	/** @param string $actorId Exact enabled session owner. @param list<string> $cardIds At most 50 canonical positive IDs, all validated before I/O.
	 * @return void Every requested card must be readable; status may not disclose protection of guessed inaccessible IDs.
	 * @throws \InvalidArgumentException Same generic missing/denied/foreign-session refusal; never a partial success.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Indeterminate native failure without private exception chains.
	 */
	public function assertReadable(string $actorId, array $cardIds): void;
}
