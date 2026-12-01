<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Mcp\Access\Excluding\CollectionExclusionSnapshot;
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;

/**
 * The Deck answer to {@see DeckObjectScope} (SC-DK): a board by its own id, a card by the board it belongs to, read
 * after the caller's native READ on the card. Any other object type, a malformed id and a missing or unreadable card
 * are never inside a restricted scope. Item facts are shared by the batch; unknown origins fail closed only when
 * item rules apply to this actor. No native card lookup is added for an unrestricted board scope.
 */
final class DeckObjectBoards implements DeckObjectScope {
	/**
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a card, after the caller's READ
	 */
	public function __construct(private BoardScope $scope, private ParentBoards $parents) {}

	/** {@inheritDoc} */
	public function allows(string $userId, string $objectType, string $objectId, ?CollectionExclusionSnapshot $snapshot = null, ?CardProtectionSnapshot $cards = null): bool {
		$cards ??= $this->scope->cards();
		$canonical = (new DecimalIdentity())->accepts($objectId);
		if ($cards->hasRules($userId) && (!$canonical || !in_array($objectType, ['board', 'card'], true))) { return false; }
		if ($objectType === 'card' && $canonical && $cards->excludes($userId, $objectId)) { return false; }
		$admit = $this->scope->predicate($userId, $snapshot);
		if ($admit === null) {
			return true;
		}
		if (!(new DecimalIdentity())->accepts($objectId)) {
			return false;
		}
		$boardId = match ($objectType) {
			'board' => (int)$objectId,
			'card' => $this->parents->ofCard($userId, (int)$objectId),
			default => null,
		};
		return $boardId !== null && $admit($boardId);
	}
}
