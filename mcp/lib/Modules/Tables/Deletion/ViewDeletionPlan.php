<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Deletion;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{NodeAudience, SchemaServices, ViewDefinition, ViewDependents};
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, TablesMessages, TablesText};
use OCA\Mcp\Modules\Tables\Reading\RelationUses;
use OCA\Mcp\Modules\Tables\TablesLinks;

/** Reads the view to delete, for a user who manages it, with who and what depends on it. */
final class ViewDeletionPlan {
	/** Tool whose plans these are. */
	public const TOOL = 'tables_delete_view';

	/**
	 * @param ViewDefinition $views the view, under the native manage permission and the scope
	 * @param SchemaServices $services installed version
	 * @param NodeAudience $audience table of the view and whether others may have it
	 * @param ViewDependents $dependents people and applications
	 * @param RelationUses $uses relation columns that take rows from the view
	 * @param TablesLinks $links links into the Tables app
	 * @param PlanState $states plan states of the instance
	 */
	public function __construct(private ViewDefinition $views, private SchemaServices $services, private NodeAudience $audience,
		private ViewDependents $dependents, private RelationUses $uses, private TablesLinks $links, private PlanState $states) {
	}

	/**
	 * @param int $viewId view to delete
	 * @param string $userId authenticated user UID
	 * @return array{owned:bool, plan:array<string, mixed>} whether the table is the user's own, and the plan
	 * @throws ToolFailure when the user cannot open or manage the view, or it is federated
	 */
	public function read(int $viewId, string $userId): array {
		['tableId' => $tableId, 'title' => $name, 'stored' => $stored, 'filter' => $filter] = $this->views->read($viewId, $userId);
		['title' => $title, 'owned' => $owned] = $this->audience->table($tableId, $userId);
		$access = $this->dependents->access($viewId, $tableId, $userId);
		$applications = $this->dependents->applications($viewId, $userId);
		$uses = $this->uses->ofView($viewId, $userId);
		$notes = [DeletionMessages::rowsStay()];
		if (!$access['tableChecked']) {
			$notes[] = DeletionMessages::tableAccessUnknown();
		}
		$notes[] = DeletionMessages::applicationsVisibleOnly();
		$notes[] = $uses['complete'] ? DeletionMessages::viewUsesVisibleOnly() : DeletionMessages::usesIncomplete();
		if (count($filter) > 1) {
			$notes[] = DeletionMessages::filterGroups();
		}
		$audience = $owned ? $this->audience->of($tableId, $viewId, $userId) : ['shared' => true, 'complete' => true];
		// An application in the plan always asks, also when the audience no longer finds it.
		$shared = $audience['shared'] || $access['removed'] !== [] || $applications !== [];
		if ($shared) {
			$notes[] = DeletionMessages::shared($owned);
		}
		if (!$audience['complete']) {
			$notes[] = DeletionMessages::audienceIncomplete();
		}
		$state = $this->states->of(self::TOOL, $userId, $stored + [
			'filter' => $filter,
			'table' => [$tableId, $title, $owned],
			'tables' => $this->services->version(),
			'access' => $access,
			'audience' => $audience,
			'applications' => $applications,
			'uses' => $uses,
		]);
		return ['owned' => $owned, 'plan' => [
			'action' => self::TOOL,
			'target' => ['viewId' => $viewId, 'url' => $this->links->view($viewId), 'title' => TablesText::display($name)],
			'table' => ['tableId' => $tableId, 'title' => TablesText::display($title)],
			'filter' => $filter,
			'sharesRemoved' => $access['removed'],
			'applications' => $applications,
			'usedBy' => $uses['uses'],
			'notes' => $notes,
			'message' => DeletionMessages::viewPlan(),
			'recoverable' => false,
			PlanState::ARGUMENT => $state,
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		] + ($shared ? ['shared' => true] : []) + ($uses['uses'] === [] ? [] : ['warnings' => [['message' => DeletionMessages::viewUsed()]]])];
	}
}
