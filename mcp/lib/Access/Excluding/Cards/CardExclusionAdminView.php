<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

/** Fixed admin projection; it has no native content service and exposes only rule metadata. */
final class CardExclusionAdminView {
	/** @param list<CardExclusionRule|CardAdministrativeRule> $rules Rules already selected by the administrative layer's own admission.
	 * @return array{rules:list<array{id:string,type:string,rules:int,createdAt:int}>,totalRules:int} Count is rules, never native cards.
	 */
	public function project(array $rules): array {
		return ['rules' => array_map(static fn (CardExclusionRule|CardAdministrativeRule $rule): array => [
			'id' => $rule->ruleId, 'type' => $rule instanceof CardExclusionRule ? 'deck.card.personal' : 'deck.card', 'rules' => 1, 'createdAt' => $rule->createdAt,
		], $rules), 'totalRules' => count($rules)];
	}
}
