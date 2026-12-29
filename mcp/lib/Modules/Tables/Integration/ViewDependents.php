<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\TablesText;

/**
 * Who and what depends on a view: its shares, which go with it, and the applications the user can open that show it. The
 * token and password of a public link never leave this class.
 */
final class ViewDependents {
	/** Most other views of the table looked up for each person. */
	private const MAX_VIEWS = 50;

	/**
	 * @param SchemaTargetReader $targets shares of a view or table the user manages
	 * @param TablesServices $services permissions and applications
	 */
	public function __construct(private SchemaTargetReader $targets, private TablesServices $services) {
	}

	/**
	 * Every share of the view with what is known about the access it leaves: `lost` for a person with no other way to the
	 * table and for a public link, `kept` for who has the table or another view of it, and `unknown` for the rest. The
	 * members of a group or team may each have another access, so theirs is never said to be lost. Other accesses are only
	 * looked up for a user who manages the table, who can already see its shares; else `tableChecked` is false.
	 *
	 * @param int $viewId view the user manages
	 * @param int $tableId its table
	 * @param string $userId authenticated user UID
	 * @return array{shares:list<array{int, string, string}>, removed:list<array{type:string, id?:string, name?:string, access:string}>, tableChecked:bool} shares for the plan state, and the same ones to show
	 * @throws ToolFailure when the shares of the view cannot be read
	 */
	public function access(int $viewId, int $tableId, string $userId): array {
		$shares = $this->targets->shares('view', $viewId, $userId);
		$permissions = $this->services->permissionsService($userId);
		$checked = TablesCalls::run(static fn (): bool => (bool)$permissions->canManageTableById($tableId, $userId));
		$keep = [];
		foreach ($checked ? $this->targets->shares('table', $tableId, $userId) : [] as $share) {
			if (($share['permissionRead'] ?? false) || ($share['permissionManage'] ?? false)) {
				$keep[$share['receiverType'] . ':' . $share['receiver']] = true;
			}
		}
		$others = $checked ? $this->otherViews($viewId, $tableId, $userId) : [];
		$removed = [];
		foreach ($shares as $share) {
			$type = (string)$share['receiverType'];
			$receiver = (string)$share['receiver'];
			$removed[] = match (true) {
				$type === 'link' => ['type' => 'link', 'access' => 'lost'],
				!in_array($type, ['user', 'group', 'circle'], true) => ['type' => 'remote', 'access' => 'unknown'],
				default => ['type' => $type, 'id' => $receiver, 'name' => TablesText::display($share['receiverDisplayName'] ?? ''), 'access' => match (true) {
					isset($keep[$type . ':' . $receiver]) => 'kept',
					!$checked || $type !== 'user' => 'unknown',
					default => $this->personal($permissions, $receiver, $tableId, $others),
				}],
			};
		}
		return ['shares' => array_map(static fn (array $share): array => [(int)$share['id'], (string)$share['receiverType'], (string)$share['receiver']], $shares),
			'removed' => $removed, 'tableChecked' => $checked];
	}

	/** @param object $permissions native permissions @param string $receiver person @param int $tableId table @param list<int> $others other views of it @return string kept, lost or unknown */
	private function personal(object $permissions, string $receiver, int $tableId, array $others): string {
		$reads = static fn (int $id, string $type): bool => TablesCalls::run(static fn (): bool => (bool)$permissions->canReadRowsByElementId($id, $type, $receiver));
		if ($reads($tableId, 'table')) {
			return 'kept';
		}
		foreach (array_slice($others, 0, self::MAX_VIEWS) as $id) {
			if ($reads($id, 'view')) {
				return 'kept';
			}
		}
		return count($others) > self::MAX_VIEWS ? 'unknown' : 'lost';
	}

	/** @param int $viewId view to delete @param int $tableId its table @param string $userId authenticated user UID @return list<int> the other views of the table */
	private function otherViews(int $viewId, int $tableId, string $userId): array {
		$views = $this->services->viewMapper($userId);
		$ids = array_map(static fn (object $view): int => (int)$view->getId(), array_values(TablesCalls::run(static fn (): array => (array)$views->findAll($tableId))));
		return array_values(array_diff($ids, [$viewId]));
	}

	/**
	 * @param int $viewId view
	 * @param string $userId authenticated user UID
	 * @return list<array{id:int, name:string}> applications of the user that show the view
	 * @throws ToolFailure when Tables cannot list the applications
	 */
	public function applications(int $viewId, string $userId): array {
		$contexts = $this->services->contextService($userId);
		$type = $this->services->viewNodeType($userId);
		$found = [];
		foreach (TablesCalls::run(static fn (): array => (array)$contexts->findAll($userId)) as $context) {
			foreach ((array)$context->getNodes() as $node) {
				if (is_array($node) && (int)($node['node_type'] ?? -1) === $type && (int)($node['node_id'] ?? 0) === $viewId) {
					$id = (int)$context->getId();
					$found[$id] = ['id' => $id, 'name' => TablesText::display($context->getName())];
				}
			}
		}
		ksort($found);
		return array_values($found);
	}
}
