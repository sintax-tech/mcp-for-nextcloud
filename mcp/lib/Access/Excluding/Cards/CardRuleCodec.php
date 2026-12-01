<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use InvalidArgumentException;
use JsonException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;
use stdClass;
use TypeError;

/** Bounded card-only configuration envelope; no native content, Calendar UID, scope row or sentinel user. */
final class CardRuleCodec {
	/** Maximum complete persisted envelope size, checked before writing. */
	public const MAX_BYTES = 1048576;

	/** @param string|null $raw Complete persisted value; null alone means the key is absent.
	 * @return CardRuleDocument Validated complete snapshot.
	 * @throws PolicyUnavailable On unknown fields/version, oversized, duplicated, inconsistent or malformed state.
	 */
	public function decode(?string $raw): CardRuleDocument {
		if ($raw === null) { return new CardRuleDocument(); }
		try {
			if (strlen($raw) > self::MAX_BYTES) { throw new InvalidArgumentException(); }
			$document = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
			if (!$document instanceof stdClass || !self::fields($document, ['v', 'personal', 'administrative'])
				|| $document->v !== 1 || !is_array($document->personal) || !is_array($document->administrative)) { throw new InvalidArgumentException(); }
			$personal = []; $administrative = []; $actors = [];
			foreach ($document->personal as $group) {
				if (!$group instanceof stdClass || !is_string($group->actor ?? null)) { throw new InvalidArgumentException(); }
				$key = IdentityKey::user($group->actor);
				if (isset($actors[$key])) { throw new InvalidArgumentException(); }
				$actors[$key] = true;
				$own = (new CardExclusionCodec())->decode($group->actor, json_encode($group, JSON_THROW_ON_ERROR));
				array_push($personal, ...$own);
			}
			foreach ($document->administrative as $row) {
				if (!$row instanceof stdClass || !self::fields($row, ['ruleId', 'cardId', 'createdAt'])
					|| !is_string($row->ruleId) || !is_string($row->cardId) || !is_int($row->createdAt)) { throw new InvalidArgumentException(); }
				$administrative[] = new CardAdministrativeRule($row->ruleId, $row->cardId, $row->createdAt);
			}
			$result = new CardRuleDocument($personal, $administrative);
			$this->validate($result);
			return $result;
		} catch (InvalidArgumentException|JsonException|TypeError|PolicyUnavailable) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
	}

	/** @param CardRuleDocument $document Complete snapshot to persist, including both layers.
	 * @return string Canonical complete envelope within the byte/rule limits.
	 * @throws PolicyUnavailable Before storage when any identity, layer or capacity is invalid.
	 */
	public function encode(CardRuleDocument $document): string {
		try {
			$this->validate($document);
			$groups = [];
			foreach ($document->personal as $rule) { $groups[IdentityKey::user($rule->actor)][] = $rule; }
			$personal = [];
			foreach ($groups as $rules) {
				$personal[] = json_decode((new CardExclusionCodec())->encode($rules[0]->actor, $rules), false, 16, JSON_THROW_ON_ERROR);
			}
			$administrative = array_map(static fn (CardAdministrativeRule $rule): array => [
				'ruleId' => $rule->ruleId, 'cardId' => $rule->cardId, 'createdAt' => $rule->createdAt,
			], $document->administrative);
			$raw = json_encode(['v' => 1, 'personal' => $personal, 'administrative' => $administrative], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			if (strlen($raw) > self::MAX_BYTES) { throw new InvalidArgumentException(); }
			return $raw;
		} catch (InvalidArgumentException|JsonException|TypeError|PolicyUnavailable) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
	}

	/** @param CardRuleDocument $document Domain snapshot. @return void Enforce combined capacity and exact layer uniqueness.
	 * @throws PolicyUnavailable On invalid records or duplicate physical/logical identities.
	 */
	private function validate(CardRuleDocument $document): void {
		if (!array_is_list($document->personal) || !array_is_list($document->administrative)
			|| count($document->personal) + count($document->administrative) > CardRuleDocument::MAX_RULES) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
		$ids = []; $identities = [];
		foreach (['personal', 'administrative'] as $layer) {
			foreach ($document->$layer as $rule) {
				if (($layer === 'personal' && !$rule instanceof CardExclusionRule) || ($layer === 'administrative' && !$rule instanceof CardAdministrativeRule)) {
					throw new PolicyUnavailable('Card exclusion policy unavailable');
				}
				$key = $layer === 'personal' ? $rule->key() : 'administrative:' . $rule->cardId;
				if (isset($ids[$rule->ruleId]) || isset($identities[$key])) { throw new PolicyUnavailable('Card exclusion policy unavailable'); }
				$ids[$rule->ruleId] = true; $identities[$key] = true;
			}
		}
	}

	/** @param stdClass $object Exact persisted JSON object. @param list<string> $fields Closed versioned shape.
	 * @return bool Unknown content/identity fields never silently disappear.
	 */
	private static function fields(stdClass $object, array $fields): bool {
		$actual = array_keys(get_object_vars($object)); sort($actual); sort($fields);
		return $actual === $fields;
	}
}
