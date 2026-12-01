<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;

/** Administrative card rule supplied by opaque input/ID, with no content lookup or personal actor identity. */
final readonly class CardAdministrativeRule {
	/** @param string $ruleId Opaque rule ID. @param string $cardId Native ID supplied by the owner, never resolved for admin content.
	 * @param int $createdAt Rule creation only. @throws InvalidArgumentException On invalid metadata or identity.
	 */
	public function __construct(public string $ruleId, public string $cardId, public int $createdAt) {
		if (preg_match('/^[a-f0-9]{32}$/D', $ruleId) !== 1 || preg_match('/^[1-9][0-9]*$/D', $cardId) !== 1
			|| (string)(int)$cardId !== $cardId || $createdAt < 0) { throw new InvalidArgumentException('Invalid administrative card rule'); }
	}
}
