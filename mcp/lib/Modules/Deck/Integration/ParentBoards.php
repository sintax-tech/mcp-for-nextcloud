<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

/**
 * The native board of a stack, a label or a card for the caller (SC-DK), read only after the caller's native READ on
 * that board or entity, so the board scope never learns about something the caller cannot read.
 */
interface ParentBoards {
	/**
	 * @param string $userId authenticated caller
	 * @param int $stackId native stack id, a deleted stack included
	 * @return int the stack's board
	 * @throws \Throwable Deck's "no permission" for a missing or unreadable stack, or any lookup failure
	 */
	public function ofStack(string $userId, int $stackId): int;

	/**
	 * @param string $userId authenticated caller
	 * @param int $labelId native label id
	 * @return int the label's board
	 * @throws \Throwable Deck's "no permission" for a missing or unreadable label, or any lookup failure
	 */
	public function ofLabel(string $userId, int $labelId): int;

	/**
	 * @param string $userId authenticated caller
	 * @param int $cardId native card id
	 * @return int|null the card's board; null when the card is missing or the caller cannot read it
	 * @throws \Throwable any other lookup failure: never answered as "missing"
	 */
	public function ofCard(string $userId, int $cardId): ?int;
}
