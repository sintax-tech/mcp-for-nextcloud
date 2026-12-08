<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\TableQueryScope;

/** The final scope gate precedes the native writer's uncertainty boundary and single attempt. */
final class ScopedRowWriter extends RowWriter {
	/** @param RowWriter $inner Existing one-attempt writer. @param TableReferences $references Current scope. @param TableQueryScope $queries Fresh rules/column references. */
	public function __construct(private RowWriter $inner, private TableReferences $references, private TableQueryScope $queries) {}
	/** @param RowWritePrepared $prepared Revalidated plan. @param string $userId Actor. @return array<string,mixed> Existing measured receipt. */
	public function write(RowWritePrepared $prepared, string $userId): array {
		$target = $prepared->target;
		$this->references->require($userId, 'table', $target->tableId);
		$this->references->require($userId, $target->type, $target->id);
		if ($prepared->request->rowId !== null) $this->references->require($userId, 'row', $prepared->request->rowId);
		if ($target->type === 'view') $this->queries->view($userId, $target->id);
		$this->queries->columns($userId, array_column($prepared->cells, 'columnId'));
		foreach ($prepared->cells as $cell) $this->references->requireColumn($userId, $target->columns[$cell['columnId']]);
		return $this->inner->write($prepared, $userId);
	}
}
