<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Modules\Deck\Integration\{DeckGatewayInterface, DeckPlanProjection};
use OCA\Mcp\Platform\Text\VisibleText;

/** Projects a scoped Deck list and its board for a confirmation plan. */
final class DeckPlanPlaces {
	/** @param DeckGatewayInterface $gateway Scoped Deck reader. */
	public function __construct(private DeckGatewayInterface $gateway) {}

	/**
	 * Where a card lands or comes from: the list, the board behind it and who owns that board.
	 *
	 * @param string $userId UID of the authenticated caller.
	 * @param int $stackId Deck list the plan is about.
	 * @param bool $display whether to mark the display fields now or keep their original values for signing
	 * @return array{stackId: int, list: string|null, board: string, owner: string, ownerDisplayName: string, shared: bool}
	 */
	public function place(string $userId, int $stackId, bool $display = true): array {
		$ownership = $this->gateway->stackOwnership($userId, $stackId);
		$list = (new DeckPlanProjection($this->gateway))->listTitle($userId, $stackId);
		$place = ['stackId' => $stackId, 'list' => $list] + self::board($ownership, $userId, display: false);
		return $display ? VisibleText::fields($place, ['list', 'board', 'ownerDisplayName']) : $place;
	}

	/**
	 * @param array{owner: string, ownerDisplayName: string, name: string} $ownership
	 * @param string $userId UID of the authenticated caller.
	 * @param bool $display whether to mark the display fields now or keep their original values for signing
	 * @return array{board: string, owner: string, ownerDisplayName: string, shared: bool}
	 */
	public static function board(array $ownership, string $userId, bool $display = true): array {
		$board = [
			'board' => $ownership['name'],
			'owner' => $ownership['owner'],
			'ownerDisplayName' => $ownership['ownerDisplayName'],
			'shared' => $ownership['owner'] !== $userId,
		];
		return $display ? VisibleText::fields($board, ['board', 'ownerDisplayName']) : $board;
	}
}
