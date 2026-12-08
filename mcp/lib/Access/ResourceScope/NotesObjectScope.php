<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

/** Notes-origin notification admission without exposing the Notes module to other modules. */
interface NotesObjectScope {
	/**
	 * @param string $userId Authenticated inbox owner.
	 * @param string $objectType Native notification object type, never a trusted folder identity by itself.
	 * @param string $objectId Native object identifier.
	 * @return bool Unrestricted preserves the inbox; unverifiable origins are denied under restriction.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the Notes policy cannot be read.
	 */
	public function allows(string $userId, string $objectType, string $objectId): bool;
}
