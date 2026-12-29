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
 * Who and what depends on a view: the people it is shared with who have no other way to the table, and the applications
 * the user can open that show it. The token and password of a public link never leave this class.
 */
class ViewDependents {
	/**
	 * @param SchemaTargetReader $targets shares of a view or table the user manages
	 * @param TablesServices $services permissions and applications
	 */
	public function __construct(private SchemaTargetReader $targets, private TablesServices $services) {
	}

	/**
	 * Access to the whole table is only looked up for a user who manages the table, who can already see its shares. For
	 * anybody else every recipient of the view is listed and `tableChecked` is false.
	 *
	 * @param int $viewId view the user manages
	 * @param int $tableId its table
	 * @param string $userId authenticated user UID
	 * @return array{shares:list<array{int, string, string}>, lose:list<array{type:string, id?:string, name?:string}>, tableChecked:bool} shares for the plan state, and who loses access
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
		$lose = [];
		foreach ($shares as $share) {
			$type = (string)$share['receiverType'];
			$receiver = (string)$share['receiver'];
			if (!in_array($type, ['user', 'group', 'circle'], true)) {
				$lose[] = ['type' => $type === 'link' ? 'link' : 'remote'];
				continue;
			}
			if (isset($keep[$type . ':' . $receiver])
				|| ($checked && $type === 'user' && TablesCalls::run(static fn (): bool => (bool)$permissions->canReadRowsByElementId($tableId, 'table', $receiver)))) {
				continue;
			}
			$lose[] = ['type' => $type, 'id' => $receiver, 'name' => TablesText::display($share['receiverDisplayName'] ?? '')];
		}
		return ['shares' => array_map(static fn (array $share): array => [(int)$share['id'], (string)$share['receiverType'], (string)$share['receiver']], $shares),
			'lose' => $lose, 'tableChecked' => $checked];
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
