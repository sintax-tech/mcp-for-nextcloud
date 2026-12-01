<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

use OCA\Mcp\Access\Grants\GrantPolicy;

/** The Tables family's selection in the current policy operation; it never grants native access. */
final class TableScope {
	/** @param GrantPolicy $policy Operation-scoped policy snapshot. */
	public function __construct(private GrantPolicy $policy) {}
	/** @param string $uid Actor. @return bool Whether a selection, including empty, restricts Tables. */
	public function restricted(string $uid): bool { return $this->policy->scopeItems($uid, 'tables') !== null; }
	/** @param string $uid Actor. @param int $tableId Native table ID. @return bool Whether admitted by scope. */
	public function allows(string $uid, int $tableId): bool {
		$items = $this->policy->scopeItems($uid, 'tables');
		return $items === null || ($tableId > 0 && in_array((string)$tableId, $items, true));
	}
	/** @param string $uid Actor. @param int $tableId Native table ID. @return void @throws TableScopeRefusal Before any effect. */
	public function require(string $uid, int $tableId): void {
		if (!$this->allows($uid, $tableId)) throw new TableScopeRefusal();
	}
	/** @param string $uid Actor. @return void @throws TableScopeRefusal New resources cannot enter a restricted scope automatically. */
	public function assertMayCreate(string $uid): void {
		if ($this->restricted($uid)) throw new TableScopeRefusal();
	}
	/**
	 * @template T
	 * @param string $uid Actor.
	 * @param list<T> $items Candidates before counting/paging.
	 * @param callable(T):int $identity Native table ID.
	 * @return list<T> Admitted candidates in their original order.
	 */
	public function filter(string $uid, array $items, callable $identity): array {
		if (!$this->restricted($uid)) return $items;
		return array_values(array_filter($items, fn (mixed $item): bool => $this->allows($uid, $identity($item))));
	}
}
