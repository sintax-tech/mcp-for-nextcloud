<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Reading\RowsRequest;

/** Checks relation-bearing query/default metadata before any row query, helper or parser. */
final class TableQueryScope {
	/** @param TableReferences $references Source/destination selection. @param TableMetadataServices $native Fresh metadata. */
	public function __construct(private TableReferences $references, private TableMetadataServices $native) {}
	/** @param string $uid Actor. @param RowsRequest $request Explicit row query. @return void */
	public function rows(string $uid, RowsRequest $request): void {
		$this->references->require($uid, $request->targetType, $request->targetId);
		if (!$this->references->restricted($uid)) return;
		if ($request->targetType === 'view') {
			$this->view($uid, $request->targetId);
		} else {
			$table = TablesCalls::run(fn (): object => $this->native->get('table', $uid)->find($request->targetId));
			foreach (TableSortRules::read($table) as $rule) {
				if (is_array($rule)) $this->column($uid, $rule['columnId'] ?? null);
			}
		}
		foreach ($request->filter ?? [] as $group) {
			foreach ($group as $rule) $this->column($uid, $rule['column_id'] ?? null);
		}
		foreach ($request->sort as $rule) $this->column($uid, $rule['column_id'] ?? null);
	}
	/** @param string $uid Actor. @param int $id View. @return void Refuses rules using excluded relation destinations. */
	public function view(string $uid, int $id): void {
		$this->references->require($uid, 'view', $id);
		if (!$this->references->restricted($uid)) return;
		$view = TablesCalls::run(fn (): object => $this->native->get('view', $uid)->find($id));
		foreach ((array)$view->getFilterArray() as $group) {
			foreach (is_array($group) ? $group : [] as $rule) {
				if (is_array($rule)) $this->column($uid, $rule['columnId'] ?? null);
			}
		}
		foreach ((array)$view->getSortArray() as $rule) {
			if (is_array($rule)) $this->column($uid, $rule['columnId'] ?? null);
		}
	}
	/** @param string $uid Actor. @param list<int> $ids Referenced or written native columns. @return void */
	public function columns(string $uid, array $ids): void {
		if (!$this->references->restricted($uid)) return;
		foreach ($ids as $id) $this->column($uid, $id);
	}
	/** @param string $uid Actor. @param mixed $id Rule column; meta columns are validated by the existing query path. @return void */
	private function column(string $uid, mixed $id): void {
		if (!is_int($id) || $id < 1) return;
		$this->references->require($uid, 'column', $id);
		$column = TablesCalls::run(fn (): object => $this->native->get('column', $uid)->find($id));
		$this->references->requireColumn($uid, (array)$column->jsonSerialize());
	}
}
