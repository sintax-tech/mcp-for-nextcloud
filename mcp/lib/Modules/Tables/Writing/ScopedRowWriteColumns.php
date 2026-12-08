<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Checking\{TableReferences, TableScopeRefusal};

/** Narrows the native write target without adding a read permission to create-only shares. */
final class ScopedRowWriteColumns extends RowWriteColumns {
	/** @param RowWriteColumns $inner Existing native write ACL/column lookup. @param TableReferences $references Scope. */
	public function __construct(private RowWriteColumns $inner, private TableReferences $references) {}
	/** @param RowWriteRequest $request Validated write. @param string $userId Actor. @return RowWriteTarget Target with admitted columns only. */
	public function target(RowWriteRequest $request, string $userId): RowWriteTarget {
		$this->references->require($userId, $request->targetType, $request->targetId);
		$target = $this->inner->target($request, $userId);
		$this->references->require($userId, 'table', $target->tableId);
		if (!$this->references->restricted($userId)) return $target;
		$columns = $target->columns;
		foreach ($columns as $id => $column) {
			if ($this->references->allowsColumn($userId, $column)) continue;
			if (array_key_exists($id, $request->cells)) throw RowWriteRefusal::column();
			if ($request->rowId === null && $target->isMandatory($id)) throw new TableScopeRefusal();
			unset($columns[$id]);
		}
		return new RowWriteTarget($target->type, $target->id, $target->tableId, $target->view, $columns,
			array_intersect_key($target->settings, $columns), $target->ownedByCaller, $target->version);
	}
}
