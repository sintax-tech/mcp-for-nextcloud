<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use Closure;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\CardColors;
use OCA\Mcp\Modules\Deck\Integration\CardCriteria;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;

/**
 * What deck_clone_card copies from the original card, read through the scoped gateway (a card outside the Deck scope or
 * protected answers like a missing one), and the permissions of this app the copy needs: deck.labels when the original
 * carries labels, as for a card created with labels, and deck.edit when it has a color, since the color is a second write.
 */
final class CloneSource {
	/**
	 * @param int $id original card
	 * @param int $stackId list of the original
	 * @param int $boardId board of the original
	 * @param string $title title of the original
	 * @param string $owner owner of the original, who also owns the copy
	 * @param string|null $color color of the original, null when none
	 * @param list<array{title:string,color:string}> $labels labels of the original, in Deck's order
	 * @param list<string> $assignees accounts assigned to the original
	 */
	private function __construct(
		public readonly int $id,
		public readonly int $stackId,
		public readonly int $boardId,
		public readonly string $title,
		public readonly string $owner,
		public readonly ?string $color,
		public readonly array $labels,
		public readonly array $assignees,
	) {
	}

	/**
	 * @param DeckGatewayInterface $gateway scoped Deck gateway
	 * @param string $userId authenticated caller
	 * @param int $cardId original card
	 * @return self the original, read now
	 * @throws \Throwable any Deck failure or the uniform missing-card refusal
	 */
	public static function read(DeckGatewayInterface $gateway, string $userId, int $cardId): self {
		$card = $gateway->findCard($userId, $cardId);
		return new self((int)$card->getId(), (int)$card->getStackId(), $gateway->cardBoardId($userId, $cardId), (string)$card->getTitle(),
			(string)$card->getOwner(), CardColors::of($card), CardColors::labels($card), CardCriteria::assignedUids($card));
	}

	/**
	 * @param Closure(string):bool $granted whether the caller holds one deck operation of this app
	 * @throws DeckRefusalException when a permission the copy needs is missing; nothing was written
	 */
	public function requireGrants(Closure $granted): void {
		if ($this->labels !== [] && !$granted('labels')) {
			throw new DeckRefusalException(DeckCloneMessages::labelsNeedGrant());
		}
		if ($this->color !== null && !$granted('edit')) {
			throw new DeckRefusalException(DeckCloneMessages::colorNeedsGrant());
		}
	}

	/** @return list<string> titles of the labels of the original */
	public function labelTitles(): array {
		return array_values(array_unique(array_column($this->labels, 'title')));
	}
}
