<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Deletion;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Integration\ViewRemover;
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Writing\TablesSharedGuard;

/** Deletes one view after reading it again: any change since the plan answers with a new plan instead. */
final class DeleteViewHandler {
	/**
	 * @param ViewDeletionPlan $plans reads the view and builds its plan
	 * @param ViewRemover $remover the one native call
	 */
	public function __construct(private ViewDeletionPlan $plans, private ViewRemover $remover) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments, with confirm and plan_state
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> MCP result
	 * @throws PlanChanged when the view or who depends on it changed; nothing was deleted
	 * @throws ToolFailure when the deletion is refused
	 * @throws UncertainWriteFailure when the view was not deleted whole, or that cannot be confirmed
	 */
	public function handle(array $arguments, string $userId): array {
		PlanState::require($arguments);
		$viewId = (int)$arguments['view_id'];
		['owned' => $owned, 'plan' => $plan] = $this->plans->read($viewId, $userId);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			$plan['warnings'] = [['message' => DeletionMessages::viewChanged()], ...$plan['warnings'] ?? []];
			throw new PlanChanged($plan);
		}
		if (isset($plan['shared']) && ($arguments['confirm_shared'] ?? false) !== true) {
			return TablesSharedGuard::request($plan['target'], DeletionMessages::shared($owned));
		}
		$whole = $this->remover->remove($viewId, $userId);
		return ToolResult::json(['status' => 'deleted', 'target' => $plan['target'], 'table' => $plan['table'], 'recoverable' => false,
			'notes' => [DeletionMessages::rowsStay(), ...$whole ? [] : [DeletionMessages::deletedThenFailed()]], 'notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}
}
