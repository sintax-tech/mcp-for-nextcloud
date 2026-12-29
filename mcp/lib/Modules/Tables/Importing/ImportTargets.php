<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{NodeAudience, RowBatchReader, SchemaServices};
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use OCA\Mcp\Modules\Tables\Reading\RowsRefusal;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\Writing\{RowWriteColumns, RowWriteRefusal, RowWriteRequest};

/** Reads the table of an import from Tables, for the plan and again right before the rows enter. */
final class ImportTargets {
	/**
	 * @param TablesSessionGuard $session checks the session is the caller's
	 * @param RowWriteColumns $columns table and columns under the native right to add rows
	 * @param RowBatchReader $rows title, total and newest row
	 * @param NodeAudience $audience whether others may have the table
	 * @param ImportRuns $runs imports so far
	 * @param SchemaServices $services installed version
	 */
	public function __construct(private TablesSessionGuard $session, private RowWriteColumns $columns, private RowBatchReader $rows, private NodeAudience $audience,
		private ImportRuns $runs, private SchemaServices $services) {
	}

	/** @param int $tableId table @param string $userId authenticated user UID @return ImportTarget the table now @throws ToolFailure when the user may not add rows to it or read them */
	public function read(int $tableId, string $userId): ImportTarget {
		try {
			$this->session->assertCaller($userId);
		} catch (RowsRefusal) {
			throw RowWriteRefusal::session();
		}
		$table = $this->columns->target(new RowWriteRequest('table', $tableId, null, [], false), $userId);
		$columns = array_keys($table->columns) ?: throw new ToolFailure(ImportRefusals::noColumn());
		$total = $this->rows->total($tableId, $columns, $userId);
		$recipients = $this->audience->recipients($tableId, $userId);
		$audience = $table->ownedByCaller ? $this->audience->of($tableId, null, $userId) : ['shared' => true, 'complete' => true];
		if ($recipients === null) {
			$audience = ['shared' => true, 'complete' => false];
		}
		return new ImportTarget($table, $this->rows->title($table, $userId), $total, $this->rows->newest($tableId, $columns, $userId), $this->runs->of($userId, $tableId),
			$audience, $recipients, $this->services->version());
	}
}
