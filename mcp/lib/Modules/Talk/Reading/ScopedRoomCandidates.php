<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Reading;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;

/** Scope before any consumer names a room or computes its counters or continuation. */
final class ScopedRoomCandidates implements RoomCandidates {
	/** @param RoomCandidates $native raw native candidates @param ConversationScope $scope current operation snapshot */
	public function __construct(private RoomCandidates $native, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function forUser(string $actor): iterable {
		$items = $this->scope->items($actor);
		if ($items === []) return;
		foreach ($this->native->forUser($actor) as $room) {
			if ($items === null || in_array((string)$room->getToken(), $items, true)) yield $room;
		}
	}
}
