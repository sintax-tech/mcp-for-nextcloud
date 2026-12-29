<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchReceipt};
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Tables\Integration\RowBatchReader;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Writing\RowWriteRequest;
use OCA\Mcp\Modules\Tables\Writing\RowWriteColumns;

/**
 * The receipt of an import, with the counts every batch receipt has. Tables only gives numbers, so a line is named as left
 * out only when the numbers are the ones the plan expected; anything else says that the lines are not known.
 */
final class ImportReceipt {
	/** @param RowBatchReader $reader total of the table @param RowWriteColumns $targets columns of the table */
	public function __construct(private RowBatchReader $reader, private RowWriteColumns $targets) {
	}

	/**
	 * @param ImportDecision $decision the approved import
	 * @param array{inserted:int, updated:int, createdColumns:int, matchedColumns:int, unread:int, errors:int} $counts what Tables counted
	 * @param bool $unchanged whether the file stayed the approved one until the end
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> counts, one sentence, and the lines that did not enter
	 */
	public function of(ImportDecision $decision, array $counts, bool $unchanged, string $userId): array {
		$rows = $decision->rows;
		$total = $rows->total();
		$inserted = min($counts['inserted'], $total);
		$expected = $unchanged && $counts['updated'] === 0 && $counts['createdColumns'] === 0 && $counts['matchedColumns'] === count($decision->plan['columns'])
			&& $counts['inserted'] === count($rows->added) && $counts['errors'] === count($rows->skipped) + $rows->blankErrors;
		// A line that is neither added nor counted as an error may be anywhere, and so may every line of a file that changed.
		$known = $unchanged && $counts['updated'] === 0 && $counts['createdColumns'] === 0 && $counts['inserted'] + $counts['errors'] === $total + $rows->blankErrors;
		$batch = ['total' => $total, BatchReceipt::APPLIED => $unchanged ? $inserted : 0, BatchReceipt::FAILED => $known ? $total - $inserted : 0];
		$batch[BatchReceipt::UNCERTAIN] = $total - $batch[BatchReceipt::APPLIED] - $batch[BatchReceipt::FAILED];
		$batch[BatchReceipt::NOT_ATTEMPTED] = 0;
		$message = BatchMessages::summary($batch) . ($batch[BatchReceipt::APPLIED] < $total ? ' ' . ImportMessages::recovery() : '');
		$after = $this->after($decision->tableId, $userId);
		$notes = array_values(array_filter([
			$unchanged ? null : ImportMessages::fileChangedDuring(),
			$counts['updated'] > 0 || $counts['createdColumns'] > 0 ? ImportMessages::unexpected() : null,
			$expected || !$unchanged ? null : ImportMessages::linesUnknown(),
			$counts['unread'] > 0 ? ImportMessages::cellsEmpty($counts['unread']) : null,
			$after === null || $after === $decision->plan['rows']['inTable'] + $counts['inserted'] ? null : ImportMessages::totalDiffers(),
			ImportMessages::noUndo(),
		]));
		return [BatchReceipt::KEY => $batch, 'message' => $message, 'target' => $decision->plan['target'], 'file' => $decision->plan['file'],
			'rowsAdded' => $counts['inserted'], 'rowsInTable' => $after, 'recoverable' => false, 'notes' => $notes]
			+ ($expected && $rows->skipped !== [] ? [BatchReceipt::FAILED => self::failed($rows)] : []) + ['notice' => TablesMessages::UNTRUSTED_NOTICE];
	}

	/** @param UncertainWriteFailure $failure what broke the import off @param ImportDecision $decision the approved import @param string $userId authenticated user UID @return UncertainWriteFailure the same, with the totals before and after when they can be read */
	public function brokenOff(UncertainWriteFailure $failure, ImportDecision $decision, string $userId): UncertainWriteFailure {
		$after = $this->after($decision->tableId, $userId);
		return $after === null ? $failure : new UncertainWriteFailure($failure->getMessage() . ' ' . ImportMessages::totals($decision->plan['rows']['inTable'], $after), 0, $failure);
	}

	/** @param ImportRows $rows lines @return list<array{index:int, label:string, reason:string}> the lines left out, in the form of a batch receipt */
	private static function failed(ImportRows $rows): array {
		$positions = array_keys($rows->added + $rows->skipped);
		sort($positions);
		$positions = array_flip($positions);
		return array_map(static fn (array $skipped): array => ['index' => $positions[$skipped['line']], 'label' => ImportMessages::line($skipped['line']), 'reason' => $skipped['reason']],
			ImportPlan::skipped($rows, ImportRows::MAX));
	}

	/** @param int $tableId table @param string $userId authenticated user UID @return int|null rows it has now, null when that cannot be read */
	private function after(int $tableId, string $userId): ?int {
		try {
			$columns = array_keys($this->targets->target(new RowWriteRequest('table', $tableId, null, [], false), $userId)->columns);
			return $this->reader->total($tableId, $columns, $userId);
		} catch (\Throwable) {
			// Reading the total is a courtesy: the import already happened.
			return null;
		}
	}
}
