<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

/** Complete card rule snapshot: personal identities and administrative targets never share a layer. */
final readonly class CardRuleDocument {
	/** Combined capacity across personal and administrative rules. */
	public const MAX_RULES = 2000;

	/** @param list<CardExclusionRule> $personal Exact actor-bound personal rules.
	 * @param list<CardAdministrativeRule> $administrative Global administrative rules, without a personal actor.
	 */
	public function __construct(public array $personal = [], public array $administrative = []) {}

	/** @param string $actor Authenticated caller. @param string $cardId Canonical native card ID.
	 * @return bool Administrative denial wins; a personal rule only denies its own actor/card pair.
	 */
	public function excludes(string $actor, string $cardId): bool {
		foreach ($this->administrative as $rule) { if ($rule->cardId === $cardId) { return true; } }
		foreach ($this->personal as $rule) { if ($rule->actor === $actor && $rule->cardId === $cardId) { return true; } }
		return false;
	}
}
