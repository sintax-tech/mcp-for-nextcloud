<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, RowWriteMessages};
use OCA\Mcp\Modules\Tables\Writing\{RowAccessRevoked, RowValueConflict, RowWritePrepared, RowWriteTarget};

/** What a list of new rows asks Tables beyond the checks of a single row. Nothing here writes. */
class RowBatchReader {
	/** Error of the Tables validators for a value they do not take. */
	private const REFUSED = 'OCA\\Tables\\Errors\\BadRequestError';
	/** Column::TYPE_META_ID: the id of the row, as a column to sort by. */
	private const ROW_ID = -1;

	/** @param TablesServices $services native readers; a list needs ones that remember nothing, see {@see FreshTablesServices} */
	public function __construct(private TablesServices $services) {
	}

	/**
	 * The gate of everything here that looks at the rows of the table: who may only add rows through a view must not learn
	 * from a refusal which values the table has.
	 *
	 * @param int $tableId table the rows go to
	 * @param string $userId authenticated user UID
	 * @throws RowAccessRevoked when the user may not read the whole table
	 */
	public function assertReadable(int $tableId, string $userId): void {
		$permissions = $this->services->permissionsService($userId);
		if (!TablesCalls::run(static fn (): bool => (bool)$permissions->canReadRowsByElementId($tableId, 'table', $userId))) {
			throw new RowAccessRevoked(RowBatchMessages::totalUnreadable());
		}
	}

	/**
	 * How many rows the table has. Tables logs a failed count and answers 0, so 0 only counts once a read of the rows,
	 * which does fail with an error, finds none either.
	 *
	 * @param int $tableId table the rows go to
	 * @param non-empty-list<int> $columnIds columns of the table, without which Tables answers no row
	 * @param string $userId authenticated user UID
	 * @return int the total, hidden rows included
	 * @throws RowAccessRevoked when the user may not read the rows of the table: without the total a repeated list would not be noticed
	 * @throws ToolFailure when the total cannot be confirmed
	 */
	public function total(int $tableId, array $columnIds, string $userId): int {
		$this->assertReadable($tableId, $userId);
		$rows = $this->services->rowService($userId);
		$total = TablesCalls::run(static fn (): int => (int)$rows->getRowsCount($tableId));
		if ($total < 1) {
			$mapper = $this->services->rowMapper($userId);
			if (TablesCalls::run(static fn (): array => (array)$mapper->findAll($columnIds, $tableId, 1, null, null, null, $userId)) !== []) {
				throw new ToolFailure(RowBatchMessages::totalUnconfirmed());
			}
		}
		return $total;
	}

	/** @param int $tableId table whose rows the user may read @param non-empty-list<int> $columnIds its columns @param string $userId authenticated user UID @return int id of the newest row, 0 when there is none */
	public function newest(int $tableId, array $columnIds, string $userId): int {
		return $this->latest($tableId, $columnIds, 1, $userId)[0]['id'] ?? 0;
	}

	/**
	 * The rows that came after one, for what Tables only counts. Call {@see self::assertReadable()} or {@see self::total()} first.
	 *
	 * @param int $tableId table whose rows the user may read
	 * @param non-empty-list<int> $columnIds columns to read
	 * @param int $after id of the last row known before
	 * @param int $limit most rows to look at
	 * @param string $userId authenticated user UID
	 * @return list<array{id:int, own:bool, values:array<int, mixed>}> in the order they were added, whether the user added each one, and its values by column id
	 */
	public function addedAfter(int $tableId, array $columnIds, int $after, int $limit, string $userId): array {
		return array_reverse(array_values(array_filter($this->latest($tableId, $columnIds, $limit, $userId), static fn (array $row): bool => $row['id'] > $after)));
	}

	/** @param int $tableId table @param non-empty-list<int> $columnIds columns to read @param int $limit most rows @param string $userId authenticated user UID @return list<array{id:int, own:bool, values:array<int, mixed>}> the newest rows first */
	private function latest(int $tableId, array $columnIds, int $limit, string $userId): array {
		$mapper = $this->services->rowMapper($userId);
		$rows = TablesCalls::run(static fn (): array => (array)$mapper->findAll($columnIds, $tableId, $limit, null, null, [['columnId' => self::ROW_ID, 'mode' => 'DESC']], $userId));
		return array_map(static fn (object $row): array => ['id' => (int)$row->getId(), 'own' => (string)$row->getCreatedBy() === $userId,
			'values' => array_column((array)$row->getData(), 'value', 'columnId')], array_values($rows));
	}

	/**
	 * @param RowWriteTarget $target checked table or view
	 * @param string $userId authenticated user UID
	 * @return string its title, as stored
	 */
	public function title(RowWriteTarget $target, string $userId): string {
		if ($target->view !== null) {
			return (string)$target->view->getTitle();
		}
		$tables = $this->services->tableMapper($userId);
		return TablesCalls::run(static fn (): string => (string)$tables->find($target->tableId)->getTitle());
	}

	/**
	 * Runs the validators RowService::create() runs before it writes, with the same values, and over the unique values a
	 * view fills in, which Tables does not check. Tables itself decides what equals a value it has, so a unique value already taken
	 * and a related row that is gone are known before anything is written. Call {@see self::assertReadable()} first: the
	 * answer tells whether the table has a value.
	 *
	 * @param RowWritePrepared $prepared checked row
	 * @param string $userId authenticated user UID
	 * @throws RowValueConflict when Tables does not take a value now
	 */
	public function assertAccepted(RowWritePrepared $prepared, string $userId): void {
		$target = $prepared->target;
		$hidden = $prepared->uniqueDefaults();
		$values = array_column($prepared->cells, 'argument', 'columnId') + $hidden;
		$mapper = $this->services->columnMapper($userId);
		$helper = $this->services->columnsHelper($userId);
		foreach (TablesCalls::run(static fn (): array => (array)$mapper->findAll(array_keys($values))) as $column) {
			$columnId = (int)$column->getId();
			try {
				$helper->getColumnBusinessObject($column)->validateValue($values[$columnId], $column, $userId, $target->tableId, null);
			} catch (\Throwable $failure) {
				if (!is_a($failure, self::REFUSED)) {
					TablesCalls::run(static fn () => throw $failure);
				}
				throw new RowValueConflict(match (true) {
					isset($hidden[$columnId]) => RowBatchMessages::hiddenValueTaken(),
					(bool)($target->columns[$columnId]['textUnique'] ?? false) => RowBatchMessages::valueTaken(),
					default => RowWriteMessages::valueRefused(),
				}, 0, $failure);
			}
		}
	}
}
