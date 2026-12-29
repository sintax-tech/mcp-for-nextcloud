<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Modules\Tables\Checking\TableScope;

/** Filters native table candidates before handlers count, paginate or project their names. */
final class ScopedTablesDiscovery extends TablesDiscovery {
	/** @param TablesDiscovery $inner Existing native ACL discovery. @param TableScope $scope Current policy. */
	public function __construct(private TablesDiscovery $inner, private TableScope $scope) {}
	/** @param string $userId Actor. @return list<array{table:object,manages:bool}> Admitted native tables. */
	public function tables(string $userId): array {
		$this->scope->restricted($userId);
		return $this->scope->filter($userId, $this->inner->tables($userId), static fn (array $entry): int => $entry['table']->getId());
	}
	/** @param int $tableId Table. @param string $userId Actor. @return bool Whether an admitted table is readable whole. */
	public function readsRows(int $tableId, string $userId): bool {
		return $this->scope->allows($userId, $tableId) && $this->inner->readsRows($tableId, $userId);
	}
}
