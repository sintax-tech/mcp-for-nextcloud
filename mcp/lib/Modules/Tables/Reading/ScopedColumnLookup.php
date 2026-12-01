<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;

/** Omits foreign relation columns before row projection, queries and column counts. */
final class ScopedColumnLookup extends ColumnLookup {
	/** @param ColumnLookup $inner Existing native ACL lookup. @param TableReferences $references Current selection and native parents. */
	public function __construct(private ColumnLookup $inner, private TableReferences $references) {}
	/** @param string $userId Actor. @param int $tableId Table. @return list<object> Admitted column metadata. */
	public function forTable(string $userId, int $tableId): array {
		$this->references->require($userId, 'table', $tableId);
		return $this->filter($userId, $this->inner->forTable($userId, $tableId));
	}
	/** @param string $userId Actor. @param int $viewId View. @return list<object> Admitted column metadata. */
	public function forView(string $userId, int $viewId): array {
		$this->references->require($userId, 'view', $viewId);
		return $this->filter($userId, $this->inner->forView($userId, $viewId));
	}
	/** @param string $uid Actor. @param list<object> $columns Authorized native columns. @return list<object> Columns with no excluded reference. */
	private function filter(string $uid, array $columns): array {
		if (!$this->references->restricted($uid)) return $columns;
		return array_values(array_filter($columns, fn (object $column): bool => $this->references->allowsColumn($uid, (array)$column->jsonSerialize())));
	}
}
