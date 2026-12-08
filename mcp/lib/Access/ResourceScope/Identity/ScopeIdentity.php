<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

/**
 * The shape of the resource ids one scope family stores in mcp_scope_items.resource_id (contracts B.2/B.3). An id is
 * accepted only in its single canonical form, exactly as stored and compared byte for byte; nothing is normalized,
 * so a variant spelling is refused instead of naming the same resource twice.
 */
interface ScopeIdentity {
	/**
	 * @param string $id candidate resource id, exactly as received or stored
	 * @return bool whether the id is a canonical id of this family
	 */
	public function accepts(string $id): bool;

	/**
	 * The canonical order of this family's ids, used for the stored item lists and the receipt values.
	 *
	 * @param string $a accepted id
	 * @param string $b accepted id
	 * @return int negative, zero or positive as $a sorts before, with or after $b
	 */
	public function compare(string $a, string $b): int;
}
