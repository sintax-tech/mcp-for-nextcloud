<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Integration\{ImportCopy, RowBatchLock, SheetImporter};
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, RowBatchMessages};
use OCA\Mcp\Modules\Tables\Writing\TablesSharedGuard;

/**
 * Imports an approved file. The file and the table are read again first, and any change answers with a new plan. Tables gets
 * the very bytes that were checked, in a copy of this app, and the grants, the table, the file and the time left are looked at
 * once more right before that, after everything that writes or waits. Tables has no hook before a row is stored, so who has the table is compared
 * again afterwards, and a change meanwhile is told. The table is held against other lists of this app. Tables gets one call
 * and is never asked twice: once it started, an error leaves the result uncertain.
 */
final class ImportFileHandler {
	/**
	 * @param ImportPlan $plans reads the file and the table
	 * @param RenewedAdmission $admission grant and scope, read again right before the import
	 * @param RowBatchLock $lock one list of rows at a time per table
	 * @param ImportCopy $copies the approved bytes for Tables
	 * @param ImportRuns $runs ends an approval once it is used
	 * @param SheetImporter $importer the one native call
	 * @param ImportReceipt $receipts what the table says about the numbers of Tables
	 * @param BatchClock $clock time one call may use
	 */
	public function __construct(private ImportPlan $plans, private RenewedAdmission $admission, private RowBatchLock $lock, private ImportCopy $copies,
		private ImportRuns $runs, private SheetImporter $importer, private ImportReceipt $receipts, private BatchClock $clock) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, with confirm and plan_state
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> MCP batch receipt, or the request to confirm a table others may have
	 * @throws PlanChanged when the file or the table changed; nothing was imported
	 * @throws ToolFailure when the import is refused; nothing was imported
	 * @throws UncertainWriteFailure when Tables started and did not say how it ended
	 */
	public function handle(array $arguments, string $userId): array {
		$end = $this->clock->start();
		PlanState::require($arguments);
		return $this->lock->run((int)$arguments['table_id'], function () use ($arguments, $userId, $end): array {
			$decision = $this->plans->read($arguments, $userId);
			$plan = $decision->plan;
			if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
				throw self::changed($decision);
			}
			if (isset($plan['shared']) && ($arguments['confirm_shared'] ?? false) !== true) {
				return TablesSharedGuard::request($plan['target'], ImportPlan::shared($decision->target->table->ownedByCaller));
			}
			$counts = $this->copies->with($decision->tableId, $decision->extension, $decision->content, fn (string $copy): array => $this->import($copy, $decision, $arguments, $userId, $end));
			$facts = $this->receipts->of($decision, $counts, $this->plans->sameAudience($decision, $userId), $userId);
			return ToolResult::structured(ToolResult::encode($facts), $facts);
		});
	}

	/**
	 * @param string $copy approved bytes, by the name Tables finds them under
	 * @param ImportDecision $decision approved import
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @param float $end moment the call has to be over
	 * @return array{inserted:int, updated:int, createdColumns:int, matchedColumns:int, unread:int, errors:int, rows:list<int>} what Tables counted and the rows it stored
	 */
	private function import(string $copy, ImportDecision $decision, array $arguments, string $userId, float $end): array {
		try {
			return $this->importer->import($decision->tableId, $decision->target->newest, $copy, $decision->config, $userId, fn () => $this->start($decision, $arguments, $userId, $end));
		} catch (UncertainWriteFailure $failure) {
			throw $this->receipts->brokenOff($failure, $decision, $userId);
		}
	}

	/**
	 * Uses the approval up and takes the last look, in this order: storing that the approval is used can take time as well. When
	 * the look says no, Tables was not asked and the approval is good again.
	 *
	 * @param ImportDecision $decision approved import
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @param float $end moment the call has to be over
	 * @return void nothing but Tables may come after it
	 * @throws PlanChanged when the table or the file changed
	 * @throws ToolFailure when a grant, the right to read the file or the time is gone
	 */
	private function start(ImportDecision $decision, array $arguments, string $userId, float $end): void {
		$this->runs->start($userId, $decision->tableId);
		$current = false;
		try {
			$current = $this->isCurrent($decision, $userId, $end);
		} finally {
			if (!$current) {
				$this->runs->cancel($userId, $decision->tableId);
			}
		}
		if (!$current) {
			throw self::changed($this->plans->read($arguments, $userId));
		}
	}

	/**
	 * @param ImportDecision $decision approved import
	 * @param string $userId authenticated user UID
	 * @param float $end moment the call has to be over
	 * @return bool whether the table and the file are still the ones of the plan
	 * @throws ToolFailure when a grant, the right to read the file or the time is gone; the time is looked at last, since every look takes some
	 */
	private function isCurrent(ImportDecision $decision, string $userId, float $end): bool {
		if (!$this->admission->admits($userId, 'tables', 'import_file', [(string)$decision->tableId])) {
			throw new ToolFailure(RowBatchMessages::accessChanged());
		}
		if (!$this->plans->isCurrentTable($decision, $userId) || !$this->plans->isCurrentFile($decision, $userId)) {
			return false;
		}
		return $this->clock->allowsAnother($end) ?: throw new ToolFailure(BatchMessages::nothingInTime());
	}

	/** @param ImportDecision $now the import as it would be now @return PlanChanged its plan, for a new approval */
	private static function changed(ImportDecision $now): PlanChanged {
		$plan = $now->plan;
		$plan['warnings'] = [['message' => ImportMessages::changed()], ...$plan['warnings'] ?? []];
		return new PlanChanged($plan);
	}
}
