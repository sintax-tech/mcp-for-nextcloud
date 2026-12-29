<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

/** Shared batch read for active native cards, with the legacy per-list fallback. */
final class DeckActiveCards {
	/** Stateless mapper helper. */
	private function __construct() {}

	/**
	 * Open cards of a board's stacks, grouped by stack in the order given.
	 *
	 * Deck 1.17 (Nextcloud 33) reads them in one query with `CardMapper::findAllForStacks()`; Deck 1.15 and 1.16
	 * (Nextcloud 31 and 32) do not have it, so their cards are read stack by stack with `findAll()`, the query the
	 * grouped one repeats: same filters (not archived, not deleted) and the same order (`order`, then `id`).
	 *
	 * @param object $cardMapper Deck's CardMapper, of whichever supported Deck is installed.
	 * @param list<int> $stackIds Stacks of one board.
	 * @return array<int, \OCA\Deck\Db\Card[]|null> Cards per stack id; a stack without cards may be null.
	 */
	public static function inStacks(object $cardMapper, array $stackIds): array {
		if (method_exists($cardMapper, 'findAllForStacks')) {
			return $cardMapper->findAllForStacks($stackIds) ?: [];
		}

		$cards = [];
		foreach ($stackIds as $stackId) {
			$found = $cardMapper->findAll($stackId);
			$cards[$stackId] = is_array($found) ? array_values($found) : [];
		}

		return $cards;
	}
}
