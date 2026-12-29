<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences};
use OCA\Mcp\Modules\Tables\Presentation\DeletionMessages;
use OCA\Mcp\Modules\Tables\Reading\RowsRefusal;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\Writing\{RowWritePrepared, RowWriteRefusal};

/**
 * The one call that deletes a row: RowService::delete(), as the Tables controllers call it. Tables removes the row in a
 * database transaction and only then tells its listeners, so an error may come after the row is gone. The row is looked
 * for again in every case, and its own absence decides the answer.
 */
final class RowRemover {
	/**
	 * @param TablesServices $services resolver of the Tables services
	 * @param TablesSessionGuard $session checks the session is the caller's, which Tables uses for the right to delete through a view
	 * @param TableReferences $references scope of the user
	 * @param TableParents $parents reads the row again, without a cache
	 */
	public function __construct(private TablesServices $services, private TablesSessionGuard $session, private TableReferences $references, private TableParents $parents) {
	}

	/**
	 * @param RowWritePrepared $prepared checked deletion
	 * @param string $userId authenticated user UID
	 * @return bool whether Tables also finished what it does after the deletion, such as Activity
	 * @throws ToolFailure when the row is still there; nothing was deleted
	 * @throws UncertainWriteFailure when the row cannot be read again
	 */
	public function remove(RowWritePrepared $prepared, string $userId): bool {
		$target = $prepared->target;
		$rowId = (int)$prepared->request->rowId;
		$this->references->require($userId, 'table', $target->tableId);
		$this->references->require($userId, 'row', $rowId);
		$service = $this->services->rowService($userId);
		try {
			$this->session->assertCaller($userId);
		} catch (RowsRefusal) {
			throw RowWriteRefusal::session();
		}
		$failure = null;
		try {
			$service->delete($rowId, $target->type === 'view' ? $target->id : null, $userId, $target->type === 'table' ? $target->id : null);
		} catch (\Throwable $e) {
			$failure = $e;
		}
		try {
			$gone = $this->parents->tableOf($userId, 'row', $rowId) === null;
		} catch (\Throwable $e) {
			throw new UncertainWriteFailure(DeletionMessages::rowUncertain($rowId), 0, $failure ?? $e);
		}
		if (!$gone) {
			throw new ToolFailure(DeletionMessages::rowKept($rowId), 0, $failure);
		}
		return $failure === null;
	}
}
