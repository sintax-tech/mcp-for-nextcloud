<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Integration\{TablesCalls, TablesServices};
use OCA\Mcp\Modules\Tables\Presentation\TablesText;
use OCA\Mcp\Modules\Tables\TablesUnavailableException;
use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, RowWriteRefusal};

/** The tables and views a relation column can point to, through the same discovery, scope and check of the other tools. */
final class RelationTargets {
	/**
	 * @param TablesDiscovery $tables tables the user can open, within the scope
	 * @param ViewsDiscovery $views views the user can open, within the scope
	 * @param ColumnLookup $columns columns the user can see
	 * @param RelationWriteGate $gate the check a relation passes when it is written
	 * @param TablesServices $services native row permission
	 */
	public function __construct(private TablesDiscovery $tables, private ViewsDiscovery $views, private ColumnLookup $columns,
		private RelationWriteGate $gate, private TablesServices $services) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @return list<array{type:string, node:object}> every table, then every view, whose rows the user can read
	 * @throws ToolFailure when the Tables app failed
	 * @throws TablesUnavailableException when Tables is not available for the user
	 */
	public function readable(string $userId): array {
		$tables = $this->tables->tables($userId);
		$permissions = $this->services->permissionsService($userId);
		$found = [];
		foreach ($tables as $entry) {
			if ($this->tables->readsRows((int)$entry['table']->getId(), $userId)) $found[] = ['type' => 'table', 'node' => $entry['table']];
		}
		foreach ($this->views->views($userId, $tables) as $entry) {
			$view = $entry['view'];
			if (TablesCalls::run(static fn (): bool => (bool)$permissions->canReadRowsByElementId((int)$view->getId(), 'view', $userId))) $found[] = ['type' => 'view', 'node' => $view];
		}
		return $found;
	}

	/**
	 * @param array{type:string, node:object} $target one of {@see self::readable()}
	 * @param string $userId authenticated user UID
	 * @return array{type:string, id:int, title:string, emoji:string, usable:bool, labelColumns:list<array{id:int, title:string, type:string}>} the target and the columns that can be its label
	 * @throws TableScopeRefusal when a saved rule of the view uses something outside the scope
	 * @throws ToolFailure when the Tables app failed
	 * @throws TablesUnavailableException when Tables is not available for the user
	 */
	public function describe(array $target, string $userId): array {
		['type' => $type, 'node' => $node] = $target;
		$id = (int)$node->getId();
		$columns = array_map(static fn (object $column): array => (array)$column->jsonSerialize(),
			$type === 'view' ? $this->columns->forView($userId, $id) : $this->columns->forTable($userId, $id));
		$labels = array_values(array_filter($columns, RelationLabel::allows(...)));
		$tableId = $type === 'view' ? (int)$node->getTableId() : $id;
		if ($labels !== []) {
			try {
				$state = $this->gate->check(['tableId' => $tableId, 'type' => 'relation', 'customSettings' => ['relationType' => $type, 'targetId' => $id,
					'labelColumn' => (int)$labels[0]['id']]], $userId, $this->services->version());
				if (ViewFilterAudience::dependsOnReader($state['filter'])) $labels = [];
			} catch (RowWriteRefusal) {
				$labels = [];
			}
		}
		return ['type' => $type, 'id' => $id, 'title' => TablesText::display($node->getTitle()), 'emoji' => TablesText::display($node->getEmoji()),
			'usable' => $labels !== [], 'labelColumns' => array_map(static fn (array $column): array => ['id' => (int)$column['id'],
				'title' => TablesText::display($column['title'] ?? ''), 'type' => (string)$column['type']], $labels)];
	}
}
