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
use OCA\Mcp\Modules\Tables\Integration\{RowBatchLock, SheetImporter};
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, RowBatchMessages};
use OCA\Mcp\Modules\Tables\Writing\TablesSharedGuard;
use OCA\Mcp\Platform\FileAccess\FileHold;

/**
 * Imports an approved file. The file and the table are read again first, and any change answers with a new plan. The table
 * is held against other lists of this app and the file against writers while Tables reads it by its path. Tables gets one
 * call and is never asked twice: once it started, an error leaves the result uncertain.
 */
final class ImportFileHandler {
	/**
	 * @param ImportPlan $plans reads the file and the table
	 * @param RenewedAdmission $admission grant and scope, read again right before the import
	 * @param RowBatchLock $lock one list of rows at a time per table
	 * @param FileHold $files keeps the file as it is
	 * @param SheetImporter $importer the one native call
	 * @param ImportReceipt $receipts what the numbers of Tables mean
	 * @param BatchClock $clock time one call may use
	 */
	public function __construct(private ImportPlan $plans, private RenewedAdmission $admission, private RowBatchLock $lock, private FileHold $files,
		private SheetImporter $importer, private ImportReceipt $receipts, private BatchClock $clock) {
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
				$plan['warnings'] = [['message' => ImportMessages::changed()], ...$plan['warnings'] ?? []];
				throw new PlanChanged($plan);
			}
			if (isset($plan['shared']) && ($arguments['confirm_shared'] ?? false) !== true) {
				return TablesSharedGuard::request($plan['target'], ImportPlan::shared($decision->owned));
			}
			if (!$this->clock->allowsAnother($end)) {
				throw new ToolFailure(BatchMessages::nothingInTime());
			}
			if (!$this->admission->admits($userId, 'tables', 'import_file', [(string)$decision->tableId])) {
				throw new ToolFailure(RowBatchMessages::accessChanged());
			}
			try {
				['result' => $counts, 'unchanged' => $unchanged] = $this->files->while($userId, $decision->source,
					fn (): array => $this->importer->import($decision->tableId, $decision->source['path'], $decision->config, $userId));
			} catch (UncertainWriteFailure $failure) {
				throw $this->receipts->brokenOff($failure, $decision, $userId);
			}
			$facts = $this->receipts->of($decision, $counts, $unchanged, $userId);
			return ToolResult::structured(ToolResult::encode($facts), $facts);
		});
	}
}
