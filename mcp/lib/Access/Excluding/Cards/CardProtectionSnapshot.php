<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Db\IdentityKey;

/** Immutable operation-local deny facts, created only from the complete validated card store. */
final readonly class CardProtectionSnapshot {
	/** @param array<string,array<string,true>> $personal Actor-keyed native IDs.
	 * @param array<string,true> $administrative Global native IDs, independent of grants/scopes.
	 */
	private function __construct(private array $personal, private array $administrative) {}

	/** @param CardRuleConfig $config Official complete local document, never an array of caller claims.
	 * @return self One fresh store read for an operation or batch; no native content is read.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable Any invalid or unavailable policy, never a permissive fallback.
	 */
	public static function fromConfig(CardRuleConfig $config): self {
		$value = (new CardRuleCodec())->decode($config->read());
		$personal = $administrative = [];
		foreach ($value->personal as $rule) { $personal[IdentityKey::user($rule->actor)][$rule->cardId] = true; }
		foreach ($value->administrative as $rule) { $administrative[$rule->cardId] = true; }
		return new self($personal, $administrative);
	}

	/** @param string $actorId Exact enabled actor supplied by the operation.
	 * @return bool Whether item filtering is required; false never grants access or bypasses native ACL/collection policy.
	 */
	public function hasRules(string $actorId): bool {
		$actor = IdentityKey::user($actorId);
		return $this->administrative !== [] || isset($this->personal[$actor]);
	}

	/** @param string $actorId Current actor, never the owner assumed from a board.
	 * @param string $cardId Canonical native card ID; board moves preserve it and copies have another ID.
	 * @return bool Global rule or this actor's own mark applies, without touching config or native services.
	 * @throws InvalidArgumentException Invalid identity, never coerced into an admitted ID.
	 */
	public function excludes(string $actorId, string $cardId): bool {
		$actor = IdentityKey::user($actorId);
		if (!(new DecimalIdentity())->accepts($cardId)) { throw new InvalidArgumentException('Invalid card identity'); }
		return isset($this->administrative[$cardId]) || isset($this->personal[$actor][$cardId]);
	}
}
