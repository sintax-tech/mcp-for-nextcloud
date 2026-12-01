<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

/** Mandatory runtime deny-policy port; absence and unavailable config never become an unrestricted path. */
interface CardProtections {
	/** @return CardProtectionSnapshot One fresh validated document for this operation, shared across all items/references.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Missing binding, unavailable storage or malformed complete policy.
	 */
	public function snapshot(): CardProtectionSnapshot;
}
