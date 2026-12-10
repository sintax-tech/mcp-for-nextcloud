<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Card;

/**
 * The native colors deck_clone_card reads and writes: the color of a card (Deck 1.18/1.19, the Decks of NC34/35) and
 * the labels of a card with their colors. The only place outside the edit path that touches Card::getColor/setColor.
 */
final class CardColors {
	/** Static access only. */
	private function __construct() {
	}

	/**
	 * @param Card $card card read through the Deck services
	 * @return string|null its color, or null when it has none
	 */
	public static function of(Card $card): ?string {
		$color = $card->getColor();
		return is_string($color) && $color !== '' ? $color : null;
	}

	/**
	 * @param Card $card card about to be written through the edit update
	 * @param string $color color it gets
	 * @return Card the same card, carrying the color
	 */
	public static function with(Card $card, string $color): Card {
		$card->setColor($color);
		return $card;
	}

	/**
	 * @param Card $card card read with its labels
	 * @return list<array{title:string,color:string}> its labels, in Deck's order
	 */
	public static function labels(Card $card): array {
		return array_map(static fn (object $label): array => ['title' => (string)$label->getTitle(), 'color' => (string)$label->getColor()],
			array_values($card->getLabels() ?? []));
	}
}
