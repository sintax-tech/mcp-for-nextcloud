<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Card;
use OCA\Deck\Service\CardService;
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;

/**
 * Clones one card through Deck's own `CardService::cloneCard()` (Deck 1.18/1.19), exactly as Deck does it.
 *
 * Deck checks read on the card and edit on the destination list, creates the copy with the title, type, position and
 * owner of the original, copies its labels (cloning them onto another board, which needs manage there, and stopping at
 * the first one it may not clone), the assignments of people who can read the copy and the description. It copies no
 * color, dates, done or archived state, attachments, comments or dependencies, and leaves the original untouched.
 */
final class DeckCardCloning {
	/**
	 * @param DeckServiceContext $services lazily resolved Deck services bound to the caller
	 * @param CardReferenceFilter $references read boundary applied to the card Deck just created
	 */
	public function __construct(private DeckServiceContext $services, private CardReferenceFilter $references) {
	}

	/**
	 * @param string $userId authenticated caller
	 * @param int $cardId card to copy, readable and not protected
	 * @param int $stackId destination list, editable
	 * @param CardProtectionSnapshot|null $protection item protection read for this operation
	 * @return Card the new card, as Deck answered it
	 * @throws \Throwable any Deck failure; the caller maps it with {@see DeckErrors}
	 */
	public function clone(string $userId, int $cardId, int $stackId, ?CardProtectionSnapshot $protection = null): Card {
		$this->services->assertUser($userId);
		$protection = CardProtectionRead::snapshot($this->services, $protection);
		CardProtectionRead::require($userId, $cardId, $protection);
		$this->services->bindUser($userId);

		/** @var CardService $cardService */
		$cardService = $this->services->get(CardService::class);

		return $this->references->filter($userId, $cardService->cloneCard($cardId, $stackId), protection: $protection);
	}
}
