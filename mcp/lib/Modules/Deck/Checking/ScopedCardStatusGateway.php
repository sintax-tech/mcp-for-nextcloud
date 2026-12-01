<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;

/**
 * Card done and archived states narrowed to the caller's board scope (SC-DK): the scope is read first, and for a
 * restricted caller the card's board, read after the native READ on the card, must be inside before Deck runs the
 * call. A card that is missing, unreadable or of a board outside gets the same refusal.
 */
final class ScopedCardStatusGateway implements CardStatusGatewayInterface {
	/**
	 * @param CardStatusGatewayInterface $inner the native card status gateway
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a card, after the caller's READ
	 */
	public function __construct(private CardStatusGatewayInterface $inner, private BoardScope $scope, private ParentBoards $parents) {}

	/** {@inheritDoc} */
	public function state(string $userId, int $cardId): array {
		$this->card($userId, $cardId);
		return $this->inner->state($userId, $cardId);
	}

	/** {@inheritDoc} */
	public function setDone(string $userId, int $cardId, bool $done): void {
		$this->card($userId, $cardId);
		$this->inner->setDone($userId, $cardId, $done);
	}

	/** {@inheritDoc} */
	public function setArchived(string $userId, int $cardId, bool $archived): void {
		$this->card($userId, $cardId);
		$this->inner->setArchived($userId, $cardId, $archived);
	}

	/** The card's board must be inside the scope; a missing or unreadable card is refused the same way. */
	private function card(string $userId, int $cardId): void {
		$this->scope->requireCard($userId, $cardId, $this->scope->cards());
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->parents->ofCard($userId, $cardId) ?? 0);
		}
	}
}
