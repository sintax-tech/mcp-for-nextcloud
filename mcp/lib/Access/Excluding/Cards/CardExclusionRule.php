<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;
use OCA\Mcp\Db\IdentityKey;

/** One personal mark follows the card ID across board moves and never follows a copied card or another actor. */
final readonly class CardExclusionRule {
	/** @param string $ruleId Opaque random rule ID. @param string $actor Exact session owner UID.
	 * @param string $cardId Canonical native positive card ID. @param int $createdAt Creation of the rule, never the card.
	 * @throws InvalidArgumentException On malformed identities or metadata.
	 */
	public function __construct(public string $ruleId, public string $actor, public string $cardId, public int $createdAt) {
		IdentityKey::user($actor);
		if (preg_match('/^[a-f0-9]{32}$/D', $ruleId) !== 1 || preg_match('/^[1-9][0-9]*$/D', $cardId) !== 1
			|| (string)(int)$cardId !== $cardId || $createdAt < 0) { throw new InvalidArgumentException('Invalid card exclusion'); }
	}

	/** @return string Internal actor+card identity, without board, title, dates, description or participant data. */
	public function key(): string {
		return IdentityKey::resource('excluded.deck.card', IdentityKey::user($this->actor) . ':' . $this->cardId);
	}
}
