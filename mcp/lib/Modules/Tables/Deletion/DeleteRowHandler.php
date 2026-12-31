<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Deletion;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Integration\RowRemover;
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Writing\TablesSharedGuard;

/** Deletes one row after reading it again: any change since the plan answers with a new plan instead. */
final class DeleteRowHandler {
	/**
	 * @param RowDeletionPlan $plans reads the row and builds its plan
	 * @param RowRemover $remover the one native call
	 */
	public function __construct(private RowDeletionPlan $plans, private RowRemover $remover) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, with confirm and plan_state
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> MCP result
	 * @throws PlanChanged when the row, its table or what uses it changed; nothing was deleted
	 * @throws ToolFailure when the deletion is refused or did not happen
	 * @throws UncertainWriteFailure when the result cannot be confirmed
	 */
	public function handle(array $arguments, string $userId): array {
		PlanState::require($arguments);
		['prepared' => $prepared, 'plan' => $plan] = $this->plans->read($arguments, $userId);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			$plan['warnings'] = [['message' => DeletionMessages::rowChanged()], ...$plan['warnings'] ?? []];
			throw new PlanChanged($plan);
		}
		if (isset($plan['shared']) && !$prepared->request->confirmShared) {
			return TablesSharedGuard::request($plan['target'], DeletionMessages::shared($prepared->target->ownedByCaller));
		}
		$whole = $this->remover->remove($prepared, $userId);
		return ToolResult::json(['status' => 'deleted', 'target' => $plan['target'], 'recoverable' => false]
			+ ($whole ? [] : ['notes' => [DeletionMessages::deletedThenFailed()]]) + ['notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}
}
