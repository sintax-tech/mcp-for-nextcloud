<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Deletion;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{NodeAudience, RowBatchReader, RowFingerprint};
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, TablesMessages, TablesText};
use OCA\Mcp\Modules\Tables\Reading\{RelationUses, RowCellText};
use OCA\Mcp\Modules\Tables\Writing\{RowWritePlan, RowWritePreflight, RowWritePrepared, RowWriteRequest, RowWriteState};

/** Reads the row to delete under the checks of a row write, and shows it whole with what else points to it. */
final class RowDeletionPlan {
	/** Tool whose plans these are. */
	public const TOOL = 'tables_delete_row';

	/**
	 * @param RowWritePreflight $preflight session, permission, scope and the row as it is now
	 * @param RowWritePlan $plans target of a row write
	 * @param RowBatchReader $reader title of the target
	 * @param RelationUses $uses relations that point to the row
	 * @param NodeAudience $audience whether others may have the table
	 * @param RowFingerprint $fingerprint the whole row, hidden columns included
	 * @param PlanState $states plan states of the instance
	 */
	public function __construct(private RowWritePreflight $preflight, private RowWritePlan $plans, private RowBatchReader $reader,
		private RelationUses $uses, private NodeAudience $audience, private RowFingerprint $fingerprint, private PlanState $states) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @return array{prepared:RowWritePrepared, plan:array<string, mixed>} the checked deletion and its plan
	 * @throws ToolFailure when the row is not there for the user, or they may not delete it, or it cannot be read whole
	 */
	public function read(array $arguments, string $userId): array {
		$prepared = $this->preflight->prepare(RowWriteRequest::deletion($arguments), $userId);
		$target = $prepared->target;
		$uses = $this->uses->ofRow($target->tableId, (int)$prepared->request->rowId, $userId);
		$text = new RowCellText();
		$values = [];
		foreach ($target->columns as $columnId => $column) {
			$cell = $text->cell($columnId, $prepared->current['values'][$columnId] ?? null);
			$values[] = ['columnId' => $columnId, 'column' => TablesText::display($column['title'] ?? '')] + $cell;
		}
		$notes = [DeletionMessages::wholeRow(), $uses['complete'] ? DeletionMessages::usesVisibleOnly() : DeletionMessages::usesIncomplete()];
		$audience = $target->ownedByCaller ? $this->audience->of($target->tableId, null, $userId) : ['shared' => true, 'complete' => true];
		if ($audience['shared']) {
			$notes[] = DeletionMessages::shared($target->ownedByCaller);
		}
		if (!$audience['complete']) {
			$notes[] = DeletionMessages::audienceIncomplete();
		}
		$title = $this->reader->title($target, $userId);
		$state = $this->states->of(self::TOOL, $userId, ['row' => RowWriteState::shown($prepared, []), 'title' => $title, 'uses' => $uses, 'audience' => $audience,
			'whole' => $this->fingerprint->of($target->tableId, (int)$prepared->request->rowId, $userId)]);
		return ['prepared' => $prepared, 'plan' => [
			'action' => self::TOOL,
			'target' => $this->plans->target($prepared) + ['title' => TablesText::display($title)],
			'values' => $values,
			'usedBy' => $uses['uses'],
			'notes' => $notes,
			'message' => DeletionMessages::rowPlan(),
			'recoverable' => false,
			PlanState::ARGUMENT => $state,
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		] + ($audience['shared'] ? ['shared' => true] : []) + ($uses['uses'] === [] ? [] : ['warnings' => [['message' => DeletionMessages::rowUsed()]]])];
	}
}
