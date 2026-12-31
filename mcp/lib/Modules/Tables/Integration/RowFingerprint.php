<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
use OCA\Mcp\Modules\Tables\Reading\RowCondition;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;

/**
 * A digest of the whole row, including the columns a view hides: the edit time of Tables has seconds only, so it does not
 * tell two changes of the same second apart. No cell leaves this class, and the digest only goes into a keyed plan state.
 */
final class RowFingerprint {
	/**
	 * @param TablesServices $services native readers
	 * @param TablesSessionGuard $session checks the session is the caller's
	 */
	public function __construct(private TablesServices $services, private TablesSessionGuard $session) {
	}

	/**
	 * @param int $tableId table of the row
	 * @param int $rowId row the user was already allowed to read
	 * @param string $userId authenticated user UID
	 * @return string digest of every cell, the edits and the columns of the table
	 * @throws ToolFailure when the whole row cannot be read; it must then not be deleted
	 */
	public function of(int $tableId, int $rowId, string $userId): string {
		$this->session->assertCaller($userId);
		$columns = $this->services->columnMapper($userId);
		$columnIds = TablesCalls::run(static fn (): array => array_map(static fn (object $column): int => (int)$column->jsonSerialize()['id'], array_values((array)$columns->findAllByTable($tableId))));
		sort($columnIds);
		$filter = RowCondition::of([[['columnId' => -1, 'operator' => 'is-equal', 'value' => (string)$rowId]]])->branches();
		$mapper = $this->services->rowMapper($userId);
		$rows = $columnIds === [] ? [] : TablesCalls::run(static fn (): array => array_values((array)$mapper->findAll($columnIds, $tableId, 2, 0, $filter, null, $userId)));
		$row = count($rows) === 1 ? (array)$rows[0]->jsonSerialize() : [];
		if ((int)($row['id'] ?? 0) !== $rowId) {
			throw new ToolFailure(TablesMessages::notFound());
		}
		$cells = (array)($row['data'] ?? []);
		usort($cells, static fn (array $a, array $b): int => (int)$a['columnId'] <=> (int)$b['columnId']);
		return hash('sha256', serialize([$columnIds, array_map(static fn (array $cell): array => [(int)$cell['columnId'], $cell['value'] ?? null], $cells),
			(string)($row['lastEditBy'] ?? ''), (string)($row['lastEditAt'] ?? '')]));
	}
}
