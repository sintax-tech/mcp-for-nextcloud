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

/** Versioned per-actor document; malformed or foreign personal state never removes a protection. */
final class CardExclusionCodec {
	/** @param string $actor UID supplied by the session, never by request data. @param string|null $raw Exact stored value or absence.
	 * @return list<CardExclusionRule> Own rules only; absence is the sole empty default.
	 * @throws PolicyUnavailable On malformed, inconsistent or foreign stored state.
	 */
	public function decode(string $actor, ?string $raw): array {
		try {
			IdentityKey::user($actor);
			if ($raw === null) { return []; }
			$document = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
			if (!$document instanceof stdClass || !self::fields($document, ['v', 'actor', 'rules'])
				|| $document->v !== 1 || $document->actor !== $actor || !is_array($document->rules)) { throw new InvalidArgumentException(); }
			$rules = []; $ids = []; $cards = [];
			foreach ($document->rules as $row) {
				if (!$row instanceof stdClass || !self::fields($row, ['ruleId', 'cardId', 'createdAt'])
					|| !is_string($row->ruleId) || !is_string($row->cardId) || !is_int($row->createdAt)) { throw new InvalidArgumentException(); }
				$rule = new CardExclusionRule($row->ruleId, $actor, $row->cardId, $row->createdAt);
				if (isset($ids[$rule->ruleId]) || isset($cards[$rule->cardId])) { throw new InvalidArgumentException(); }
				$ids[$rule->ruleId] = true; $cards[$rule->cardId] = true; $rules[] = $rule;
			}
			return $rules;
		} catch (InvalidArgumentException|JsonException) { throw new PolicyUnavailable('Personal card exclusion policy unavailable'); }
	}

	/** @param string $actor Exact session owner. @param list<CardExclusionRule> $rules Own personal rules.
	 * @return string Canonical complete document, including a legitimate explicit empty list.
	 * @throws PolicyUnavailable When a caller mixes actors or duplicates a rule/card.
	 */
	public function encode(string $actor, array $rules): string {
		$rows = [];
		foreach ($rules as $rule) {
			if (!$rule instanceof CardExclusionRule || $rule->actor !== $actor) { throw new PolicyUnavailable('Personal card exclusion policy unavailable'); }
			$rows[] = ['ruleId' => $rule->ruleId, 'cardId' => $rule->cardId, 'createdAt' => $rule->createdAt];
		}
		$raw = json_encode(['v' => 1, 'actor' => $actor, 'rules' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$this->decode($actor, $raw);
		return $raw;
	}

	/** @param stdClass $value Stored JSON object. @param list<string> $fields Exact fields of this version.
	 * @return bool No content fields or ambiguous list/object coercions are admitted.
	 */
	private static function fields(stdClass $value, array $fields): bool {
		$actual = array_keys(get_object_vars($value)); sort($actual); sort($fields);
		return $actual === $fields;
	}
}
