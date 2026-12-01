<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\TableQueryScope;

/** Current-state reads use the narrowed target and never inspect an excluded row or relation. */
final class ScopedRowCurrentState extends RowCurrentState {
	/** @param RowCurrentState $inner Existing native row-membership check. @param TableReferences $references Scope. @param TableQueryScope $queries Saved rules. */
	public function __construct(private RowCurrentState $inner, private TableReferences $references, private TableQueryScope $queries) {}
	/** @param RowWriteTarget $target Narrowed write target. @param int $rowId Updated row. @param string $userId Actor. @return array{values:array<int,mixed>,lastEditAt:string} Current admitted values. */
	public function read(RowWriteTarget $target, int $rowId, string $userId): array {
		$this->references->require($userId, 'table', $target->tableId);
		$this->references->require($userId, 'row', $rowId);
		if ($target->type === 'view') $this->queries->view($userId, $target->id);
		foreach ($target->columns as $column) $this->references->requireColumn($userId, $column);
		return $this->inner->read($target, $rowId, $userId);
	}
}
