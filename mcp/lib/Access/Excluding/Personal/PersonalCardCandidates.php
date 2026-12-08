<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use InvalidArgumentException;

/**
 * Native Deck reading for the owner's card picker (UI-SC, N5). Declared here; the Deck module implements it in its
 * Integration folder and binds it through its Registration (EX-2a). It reads for the session owner only, without MCP
 * scope, grants or exclusions, after Deck's own READ on the board; the implementation checks $actorId against the
 * enabled session byte for byte. A native failure is thrown, never answered as an empty page.
 */
interface PersonalCardCandidates {
	/**
	 * Boards the session reads, for the picker's board choice.
	 *
	 * @param string $actorId session owner
	 * @param string|null $cursor opaque cursor of the previous page, null for the first page
	 * @return array{items: list<array{boardId:string, title:string}>, nextCursor:?string} at most 50 boards
	 * @throws \Throwable when Deck cannot be read
	 */
	public function boards(string $actorId, ?string $cursor): array;

	/**
	 * Cards of one board the session reads, with Deck's card limit and search cursor at the source.
	 * Browsing seeks native stack IDs through at most 500 stack metadata rows; an oversized board refuses
	 * generically, never truncates silently. No whole-board card scan is used. Empty stacks may yield a next cursor.
	 *
	 * @param string $actorId session owner
	 * @param PersonalCardQuery $query one bounded page
	 * @return array{items: list<array{cardId:string, title:string, stackTitle:string}>, nextCursor:?string}
	 * @throws InvalidArgumentException for a board the session cannot read, answered like a missing one
	 * @throws \Throwable when Deck cannot be read
	 */
	public function page(string $actorId, PersonalCardQuery $query): array;

	/**
	 * Titles of the owner's own marked cards, read again for the owner's list; never called by an administrative route.
	 *
	 * @param string $actorId session owner
	 * @param list<string> $cardIds at most 50 canonical card ids from the owner's own marks
	 * @return array<string, array{title:string, boardTitle:string}> by card id; a missing or unreadable card is absent
	 * @throws \Throwable when Deck cannot be read
	 */
	public function describe(string $actorId, array $cardIds): array;
}
