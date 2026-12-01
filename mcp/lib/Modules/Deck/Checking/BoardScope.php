<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;

/**
 * The board scope of the Deck family (SC-DK, contract B.5): the boards the administrator kept for the caller, read
 * from the current operation's policy snapshot. It only narrows what native ACL, grants and Guests already allow and
 * never admits a board by itself. Unrestricted is the 1.4 behavior; a board outside a restricted scope is refused
 * with the same answer as a board that does not exist or cannot be read, so existence never leaks; a scope that
 * cannot be read is unavailability, never "unrestricted".
 */
final class BoardScope {
	/** Scope module of the Deck family. */
	public const MODULE = 'deck';

	/** @param GrantPolicy $policy Caller-bound policy operation holding the scope snapshot. */
	public function __construct(private GrantPolicy $policy) {}

	/**
	 * Asked before anything about a board is looked up natively, so an unreadable scope answers the same whether the
	 * board exists or not.
	 *
	 * @param string $userId authenticated caller
	 * @return bool whether the caller is restricted to chosen boards
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	public function restricted(string $userId): bool {
		return $this->items($userId) !== null;
	}

	/**
	 * @param string $userId authenticated caller
	 * @param int $boardId native board id
	 * @return bool whether the board is inside the caller's scope; always true when unrestricted
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	public function allows(string $userId, int $boardId): bool {
		$items = $this->items($userId);
		return $items === null || ($boardId > 0 && in_array((string)$boardId, $items, true));
	}

	/**
	 * @param string $userId authenticated caller
	 * @param int $boardId native board id
	 * @throws DeckRefusalException with the "not found or no permission" message for a board outside the scope
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	public function require(string $userId, int $boardId): void {
		if (!$this->allows($userId, $boardId)) {
			throw new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden());
		}
	}

	/**
	 * Keeps the items whose board is inside the scope, in their order, before anything is formatted or counted.
	 *
	 * @template T
	 * @param string $userId authenticated caller
	 * @param list<T> $items items of any shape
	 * @param callable(T): int $boardOf native board id of one item
	 * @return list<T> the items inside the scope; all of them when unrestricted
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	public function filter(string $userId, array $items, callable $boardOf): array {
		$allowed = $this->items($userId);
		if ($allowed === null) {
			return $items;
		}
		return array_values(array_filter($items, static fn (mixed $item): bool => in_array((string)$boardOf($item), $allowed, true)));
	}

	/**
	 * A board created under a restricted scope would never enter it: the creation is refused before Deck runs.
	 *
	 * @param string $userId authenticated caller
	 * @throws DeckRefusalException when the caller is restricted to chosen boards
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	public function assertMayCreateBoard(string $userId): void {
		if ($this->restricted($userId)) {
			throw new DeckRefusalException(DeckRefusalMessages::boardScopeRestricted());
		}
	}

	/**
	 * @return list<string>|null the allowed board ids, possibly none; null when unrestricted
	 * @throws PolicyUnavailable when the scope cannot be read
	 */
	private function items(string $userId): ?array {
		return $this->policy->scopeItems($userId, self::MODULE);
	}
}
