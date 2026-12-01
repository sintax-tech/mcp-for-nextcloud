<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;

use OCA\Mcp\Modules\Deck\Integration\AssignedCardLookup;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;

/**
 * The card ids assigned to a meeting participant, narrowed to the caller's board scope (SC-DK) before the meeting
 * preparation reads any of them: a card of a board outside, missing or unreadable is dropped without a count. The
 * scope is read before the native assignment lookup; an unrestricted caller gets the 1.4 list.
 */
final class ScopedAssignedCardLookup implements AssignedCardLookup {
	/**
	 * @param AssignedCardLookup $inner the native assignment lookup
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a card, after the caller's READ
	 */
	public function __construct(private AssignedCardLookup $inner, private BoardScope $scope, private ParentBoards $parents) {}

	/** {@inheritDoc} */
	public function ids(string $userId, string $participantUid, ?CardProtectionSnapshot $protection = null): array {
		$cards = $protection ?? $this->scope->cards();
		$admit = $this->scope->predicate($userId);
		$ids = $this->inner->ids($userId, $participantUid, $cards);
		if ($admit === null && !$cards->hasRules($userId)) {
			return $ids;
		}
		return array_values(array_filter($ids, function (int $cardId) use ($userId, $admit, $cards): bool {
			if ($cardId < 1 || $cards->excludes($userId, (string)$cardId)) { return false; }
			if ($admit === null) { return true; }
			$boardId = $this->parents->ofCard($userId, $cardId);
			return $boardId !== null && $admit($boardId);
		}));
	}
}
