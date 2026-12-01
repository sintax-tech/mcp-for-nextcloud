<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\CardMapper;
use OCA\Mcp\Access\Excluding\Cards\{CardProtectionSnapshot, CardRuleDocument};
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Native bounded paging after the caller's stack READ, before assignments, references, offset and limit. */
final class AdmittedCardPage {
	/** Native page size; independent of the requested public offset. */
	private const CHUNK = 100;

	/** @param CardMapper $cards Official Deck mapper, used only after the owning query's READ check. */
	public function __construct(private CardMapper $cards) {}

	/** @param string $actor Exact caller. @param int $stack Native list. @param int $limit Public page size.
	 * @param int $offset Number of admitted cards to skip. @param CardProtectionSnapshot $snapshot Mandatory batch facts.
	 * @return array Native entities, not yet enriched. An indeterminate search never invents a total.
	 */
	public function read(string $actor, int $stack, int $limit, int $offset, CardProtectionSnapshot $snapshot): array {
		if ($limit < 1 || $offset < 0 || $offset > PHP_INT_MAX - $limit - CardRuleDocument::MAX_RULES - 1) {
			throw new PolicyUnavailable('Deck page unavailable');
		}
		if (!$snapshot->hasRules($actor)) { return array_values($this->cards->findAll($stack, $limit, $offset) ?: []); }
		$budget = $offset + $limit + CardRuleDocument::MAX_RULES + 1;
		$kept = [];
		$skipped = 0;
		$seen = [];
		for ($position = 0; $position < $budget; ) {
			$size = min(self::CHUNK, $budget - $position);
			$page = array_values($this->cards->findAll($stack, $size, $position) ?: []);
			if (count($page) > $size) { throw new PolicyUnavailable('Deck page unavailable'); }
			foreach ($page as $card) {
				$id = (int)$card->getId();
				if ($id < 1 || isset($seen[$id])) { throw new PolicyUnavailable('Deck page unavailable'); }
				$seen[$id] = true;
				if (!CardProtectionRead::allows($actor, $id, $snapshot)) { continue; }
				if ($skipped++ < $offset) { continue; }
				$kept[] = $card;
				if (count($kept) === $limit) { return $kept; }
			}
			if (count($page) < $size) { return $kept; }
			$position += $size;
		}
		throw new PolicyUnavailable('Deck page unavailable');
	}
}
