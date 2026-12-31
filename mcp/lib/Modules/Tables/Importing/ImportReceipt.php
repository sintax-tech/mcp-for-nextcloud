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

/**
 * The receipt of an import, with the counts every batch receipt has. Tables only gives numbers, and it counts a row as an
 * error even when it broke after the row was there. So the rows stored while it ran are read back: a line entered when its
 * values are in one of them, never because an equal row came from elsewhere at the same time. Another app can add rows in the
 * very same process, which look the same: when there are more rows than Tables counted, no line is called applied. A line is
 * left out for sure only when everything went as the plan said, and any other line is uncertain. All of them are when other
 * people got the table meanwhile, since nobody agreed to that.
 */
final class ImportReceipt {
	/** Rows somebody else may have added meanwhile and that are looked at too. */
	private const OTHERS = 50;

	/** @param RowBatchReader $reader total and new rows of the table */
	public function __construct(private RowBatchReader $reader) {
	}

	/**
	 * @param ImportDecision $decision the approved import
	 * @param array{inserted:int, updated:int, createdColumns:int, matchedColumns:int, unread:int, errors:int, rows:list<int>} $counts what Tables counted and the rows announced meanwhile
	 * @param bool $sameAudience the people who had the table when it was approved are known, and still are the ones who have it
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> counts, one sentence, and the lines that did not enter
	 */
	public function of(ImportDecision $decision, array $counts, bool $sameAudience, string $userId): array {
		$rows = $decision->rows;
		$total = $rows->total();
		$found = $this->found($decision, $counts['rows'], $counts['inserted'], $userId);
		$expected = $sameAudience && $found === count($rows->added) && $counts['updated'] === 0 && $counts['createdColumns'] === 0 && $counts['matchedColumns'] === count($decision->plan['columns'])
			&& $counts['inserted'] === count($rows->added) && $counts['errors'] === count($rows->skipped) - $rows->uncounted + $rows->blankErrors;
		$batch = ['total' => $total, BatchReceipt::APPLIED => $sameAudience ? $found ?? 0 : 0, BatchReceipt::FAILED => $expected ? count($rows->skipped) : 0];
		$batch[BatchReceipt::UNCERTAIN] = $total - $batch[BatchReceipt::APPLIED] - $batch[BatchReceipt::FAILED];
		$batch[BatchReceipt::NOT_ATTEMPTED] = 0;
		$message = BatchMessages::summary($batch) . ($batch[BatchReceipt::APPLIED] < $total ? ' ' . ImportMessages::recovery() : '');
		$after = $this->after($decision, $userId);
		$notes = array_values(array_filter([
			$sameAudience ? null : ImportMessages::audienceChanged(),
			$decision->target->audience['complete'] ? null : ImportMessages::audienceIncomplete(),
			$counts['updated'] > 0 || $counts['createdColumns'] > 0 ? ImportMessages::unexpected() : null,
			$expected || !$sameAudience && $found !== null ? null : ($found === null ? ImportMessages::notReadBack() : ImportMessages::linesUnknown()),
			$counts['unread'] > 0 ? ImportMessages::cellsEmpty($counts['unread']) : null,
			$after === null || $after === $decision->target->total + $counts['inserted'] ? null : ImportMessages::totalDiffers(),
			ImportMessages::noUndo(),
		]));
		return [BatchReceipt::KEY => $batch, 'message' => $message, 'target' => $decision->plan['target'], 'file' => $decision->plan['file'],
			'rowsCounted' => $counts['inserted'], 'rowsInTable' => $after, 'recoverable' => false, 'notes' => $notes]
			+ ($expected && $rows->skipped !== [] ? [BatchReceipt::FAILED => self::failed($rows)] : []) + ['notice' => TablesMessages::UNTRUSTED_NOTICE];
	}

	/** @param UncertainWriteFailure $failure what broke the import off @param ImportDecision $decision the approved import @param string $userId authenticated user UID @return UncertainWriteFailure the same, with the totals before and after when they can be read */
	public function brokenOff(UncertainWriteFailure $failure, ImportDecision $decision, string $userId): UncertainWriteFailure {
		$after = $this->after($decision, $userId);
		return $after === null ? $failure : new UncertainWriteFailure($failure->getMessage() . ' ' . ImportMessages::totals($decision->target->total, $after), 0, $failure);
	}

	/** @param ImportRows $rows lines @return list<array{index:int, label:string, reason:string}> the lines left out, in the form of a batch receipt */
	private static function failed(ImportRows $rows): array {
		$positions = array_keys($rows->added + $rows->skipped);
		sort($positions);
		$positions = array_flip($positions);
		return array_map(static fn (array $skipped): array => ['index' => $positions[$skipped['line']], 'label' => ImportMessages::line($skipped['line']), 'reason' => $skipped['reason']],
			ImportPlan::skipped($rows, ImportRows::MAX));
	}

	/**
	 * @param ImportDecision $decision the approved import
	 * @param list<int> $stored ids of the rows announced while it ran
	 * @param int $inserted rows Tables counted
	 * @param string $userId authenticated user UID
	 * @return int|null lines whose values are in those rows, in the order of the file; none when Tables did not count every row the user added meanwhile, since the others cannot be told apart; null when the rows cannot be read
	 */
	private function found(ImportDecision $decision, array $stored, int $inserted, string $userId): ?int {
		$columns = $decision->target->table->columns;
		try {
			$this->reader->assertReadable($decision->tableId, $userId);
			$new = $this->reader->addedAfter($decision->tableId, array_keys($columns), $decision->target->newest, $decision->rows->total() + self::OTHERS, $userId);
		} catch (\Throwable) {
			return null;
		}
		$foreign = array_filter($new, static fn (array $row): bool => !$row['own'] && in_array($row['id'], $stored, true));
		if (count($stored) - count($foreign) !== $inserted) {
			return 0;
		}
		$found = $next = 0;
		foreach ($decision->rows->added as $values) {
			for ($index = $next; $index < count($new); $index++) {
				if ($new[$index]['own'] && in_array($new[$index]['id'], $stored, true) && self::holds($new[$index]['values'], $values, $columns)) {
					$found++;
					$next = $index + 1;
					break;
				}
			}
		}
		return $found;
	}

	/** @param array<int, mixed> $stored values of a row @param array<int, mixed> $values the ones of a line @param array<int, array<string, mixed>> $columns columns of the table @return bool whether the row holds every value of the line */
	private static function holds(array $stored, array $values, array $columns): bool {
		foreach ($values as $id => $value) {
			if (!ImportedText::same($columns[$id], $value, $stored[$id] ?? null)) {
				return false;
			}
		}
		return true;
	}

	/** @param ImportDecision $decision the approved import @param string $userId authenticated user UID @return int|null rows the table has now, null when that cannot be read */
	private function after(ImportDecision $decision, string $userId): ?int {
		try {
			return $this->reader->total($decision->tableId, array_keys($decision->target->table->columns), $userId);
		} catch (\Throwable) {
			// Reading the total is a courtesy: the import already happened.
			return null;
		}
	}
}
