<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;

/** One exact rule addition/removal, never an in-place identity rewrite or a cross-actor mutation. */
final class CardRuleDelta {
	/** Pure validation only. */
	private function __construct() {}

	/** @param string $action Closed update/undo action. @param string $actor Session actor.
	 * @param string|null $before Complete old envelope. @param string|null $after Complete new envelope.
	 * @return void @throws InvalidArgumentException For a no-op, multi-rule change or foreign layer.
	 */
	public static function validate(string $action, string $actor, ?string $before, ?string $after): void {
		$codec = new CardRuleCodec();
		$a = self::rows($codec->decode($before));
		$b = self::rows($codec->decode($after));
		foreach (array_intersect_key($a, $b) as $id => $row) {
			if ($row !== $b[$id]) { throw new InvalidArgumentException(); }
		}
		$added = array_diff_key($b, $a);
		$removed = array_diff_key($a, $b);
		if (count($added) + count($removed) !== 1) { throw new InvalidArgumentException(); }
		if (in_array($action, [CardProtectionCommands::PERSONAL_UPDATE, CardProtectionCommands::PERSONAL_UNDO], true)) {
			foreach ([...array_values($added), ...array_values($removed)] as $row) {
				if ($row['layer'] !== 'personal' || $row['actor'] !== $actor) { throw new InvalidArgumentException(); }
			}
		} elseif ($action === CardProtectionCommands::ADMIN_UPDATE) {
			foreach ($added as $row) { if ($row['layer'] !== 'administrative') { throw new InvalidArgumentException(); } }
		} elseif ($action !== CardProtectionCommands::ADMIN_UNDO) { throw new InvalidArgumentException(); }
	}

	/** @param CardRuleDocument $document Validated complete envelope. @return array<string,array> Exact immutable records indexed by opaque ID. */
	private static function rows(CardRuleDocument $document): array {
		$rows = [];
		foreach ($document->personal as $rule) {
			$rows[$rule->ruleId] = ['layer' => 'personal', 'actor' => $rule->actor, 'cardId' => $rule->cardId, 'createdAt' => $rule->createdAt];
		}
		foreach ($document->administrative as $rule) {
			$rows[$rule->ruleId] = ['layer' => 'administrative', 'actor' => null, 'cardId' => $rule->cardId, 'createdAt' => $rule->createdAt];
		}
		return $rows;
	}
}
