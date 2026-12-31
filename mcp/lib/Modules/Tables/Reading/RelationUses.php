<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences, ViewCandidates};
use OCA\Mcp\Modules\Tables\Presentation\TablesText;

/**
 * Where a row or a view is used as the target of a relation column, among the tables and views the user can open. Tables
 * keeps such a relation when its target is deleted, and it then leads nowhere. This never proves that nothing else uses
 * the target: other people's tables stay unseen, and the search is bounded.
 */
final class RelationUses {
	/** Most tables and views whose columns are read. */
	private const MAX_NODES = 200;
	/** Most places a relation column is shown in whose rows are counted. */
	private const MAX_COLUMNS = 20;

	/**
	 * @param TablesDiscovery $tables tables the user can open
	 * @param ViewCandidates $views views the user can open
	 * @param ColumnLookup $columns columns of each
	 * @param RowReader $rows counts the rows that point to the target
	 * @param TableReferences $references scope of the user
	 * @param TableParents $parents table of a view
	 */
	public function __construct(private TablesDiscovery $tables, private ViewCandidates $views, private ColumnLookup $columns,
		private RowReader $rows, private TableReferences $references, private TableParents $parents) {
	}

	/**
	 * @param int $tableId table of the row
	 * @param int $rowId row
	 * @param string $userId authenticated user UID
	 * @return array{uses:list<array{type:string, id:int, title:string, columnId:int, column:string, rows:int, more:bool}>, complete:bool} columns with rows that point to it; complete is false when something visible was not checked
	 */
	public function ofRow(int $tableId, int $rowId, string $userId): array {
		$found = $this->columns($userId, fn (array $settings): bool => match ($settings['relationType'] ?? null) {
			'table' => (int)($settings['targetId'] ?? 0) === $tableId,
			'view' => $this->parents->tableOf($userId, 'view', (int)($settings['targetId'] ?? 0)) === $tableId,
			default => false,
		});
		$uses = [];
		foreach (array_slice($found['columns'], 0, self::MAX_COLUMNS) as $column) {
			try {
				$page = $this->rows->page(RowsRequest::of([$column['type'] . '_id' => $column['id'], 'limit' => RowsRequest::MAX_LIMIT,
					'filter' => [[['column_id' => $column['columnId'], 'operator' => 'is-equal', 'value' => $rowId]]]]), $userId);
			} catch (ToolFailure) {
				$found['complete'] = false;
				continue;
			}
			$rows = count(array_filter($page['rows'], static fn (array $row): bool => $row['id'] !== $rowId));
			if ($rows > 0) {
				$uses[] = $column + ['rows' => $rows, 'more' => $page['hasMore']];
			}
		}
		return ['uses' => $uses, 'complete' => $found['complete'] && count($found['columns']) <= self::MAX_COLUMNS];
	}

	/**
	 * @param int $viewId view
	 * @param string $userId authenticated user UID
	 * @return array{uses:list<array{type:string, id:int, title:string, columnId:int, column:string}>, complete:bool} relation columns that take their rows from it
	 */
	public function ofView(int $viewId, string $userId): array {
		$found = $this->columns($userId, static fn (array $settings): bool => ($settings['relationType'] ?? null) === 'view' && (int)($settings['targetId'] ?? 0) === $viewId);
		$once = [];
		foreach ($found['columns'] as $column) {
			$once[$column['columnId']] ??= $column;
		}
		return ['uses' => array_values($once), 'complete' => $found['complete']];
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param \Closure(array<string, mixed>): bool $points whether the settings of a relation column point to the target
	 * @return array{columns:list<array{type:string, id:int, title:string, columnId:int, column:string}>, complete:bool} matching columns, once for each table or view that shows them: two views may show different rows
	 */
	private function columns(string $userId, \Closure $points): array {
		$columns = [];
		$complete = true;
		$tables = $this->tables->tables($userId);
		$nodes = array_map(static fn (array $entry): array => ['table', $entry['table']], $tables);
		$whole = [];
		foreach ($this->views->views($userId, $tables) as $entry) {
			$tableId = (int)$entry['view']->getTableId();
			// A view shows nothing more than a table whose rows the user reads. Permission to create opens the columns of a table, not its rows.
			if (!isset($whole[$tableId])) {
				try {
					$whole[$tableId] = $this->tables->readsRows($tableId, $userId);
				} catch (ToolFailure) {
					// Not known: the view is asked, and the answer says something may be missing.
					$whole[$tableId] = false;
					$complete = false;
				}
			}
			if (!$whole[$tableId] && $this->references->allows($userId, 'table', $tableId)) {
				$nodes[] = ['view', $entry['view']];
			}
		}
		foreach (array_slice($nodes, 0, self::MAX_NODES) as [$type, $node]) {
			$id = (int)$node->getId();
			try {
				$native = $type === 'view' ? $this->columns->forView($userId, $id) : $this->columns->forTable($userId, $id);
				foreach ($native as $column) {
					$data = (array)$column->jsonSerialize();
					$columnId = (int)($data['id'] ?? 0);
					if (($data['type'] ?? '') === 'relation' && $points((array)($data['customSettings'] ?? []))) {
						$columns[] = ['type' => $type, 'id' => $id, 'title' => TablesText::display($node->getTitle()),
							'columnId' => $columnId, 'column' => TablesText::display($data['title'] ?? '')];
					}
				}
			} catch (ToolFailure) {
				$complete = false;
			}
		}
		return ['columns' => $columns, 'complete' => $complete && count($nodes) <= self::MAX_NODES];
	}
}
