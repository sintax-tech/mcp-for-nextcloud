<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, RowWriteMessages};
use OCA\Mcp\Modules\Tables\Writing\{RowAccessRevoked, RowValueConflict, RowWritePrepared, RowWriteTarget};

/** What a list of new rows asks Tables beyond the checks of a single row. Nothing here writes. */
class RowBatchReader {
	/** Error of the Tables validators for a value they do not take. */
	private const REFUSED = 'OCA\\Tables\\Errors\\BadRequestError';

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
	 * How many rows the table has. Tables logs a failed count and answers 0, so 0 is only ever compared with the approved
	 * total, never read as an empty table.
	 *
	 * @param int $tableId table the rows go to
	 * @param string $userId authenticated user UID
	 * @return int the total, hidden rows included
	 * @throws RowAccessRevoked when the user may not read the rows of the table: without the total a repeated list would not be noticed
	 */
	public function total(int $tableId, string $userId): int {
		$this->assertReadable($tableId, $userId);
		$rows = $this->services->rowService($userId);
		return TablesCalls::run(static fn (): int => (int)$rows->getRowsCount($tableId));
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
	 * Runs the validators RowService::create() runs before it writes, with the same values, so a unique value already taken
	 * and a related row that is gone are known before anything is written. Call {@see self::assertReadable()} first: the
	 * answer tells whether the table has a value.
	 *
	 * @param RowWritePrepared $prepared checked row
	 * @param string $userId authenticated user UID
	 * @throws RowValueConflict when Tables does not take a value now
	 */
	public function assertAccepted(RowWritePrepared $prepared, string $userId): void {
		$target = $prepared->target;
		$values = array_column($prepared->cells, 'argument', 'columnId');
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
				throw new RowValueConflict((bool)($target->columns[$columnId]['textUnique'] ?? false)
					? RowBatchMessages::valueTaken() : RowWriteMessages::valueRefused(), 0, $failure);
			}
		}
	}
}
