<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\TablesText;
use OCA\Mcp\Modules\Tables\Reading\{ColumnLookup, RowCellText};

/** The saved filter of a view its manager is about to lose, readable: a rule on a column the user cannot see only says it exists. */
final class SavedViewFilter {
	/** Meta columns every row has. */
	private const META = [-1 => 'id', -2 => 'created by', -3 => 'last edited by', -4 => 'created at', -5 => 'last edited at'];
	/** Prefix of the stored value that names a selection option. */
	private const OPTION = '@selection-id-';

	/** @param ColumnLookup $columns columns the user can see, within their scope */
	public function __construct(private ColumnLookup $columns) {
	}

	/**
	 * @param object $view native view the user manages
	 * @param string $userId authenticated user UID
	 * @return list<list<array{columnId?:int, column?:string, operator?:string, value?:mixed, truncated?:true, totalChars?:int, hidden?:true}>> groups of rules
	 * @throws ToolFailure when the filter or the columns cannot be read
	 */
	public function of(object $view, string $userId): array {
		$stored = $view->getFilter();
		if ($stored === null || $stored === '' || $stored === '[]' || $stored === 'null') {
			return [];
		}
		$native = SchemaNativeCalls::run(static fn (): array => (array)$view->getFilterArray());
		$columns = $this->visible($view, $userId);
		$text = new RowCellText();
		$groups = [];
		foreach ($native as $group) {
			$rules = [];
			foreach ((array)$group as $rule) {
				$id = is_array($rule) ? (int)($rule['columnId'] ?? 0) : 0;
				$column = $columns[$id] ?? null;
				if ($column === null && !isset(self::META[$id])) {
					$rules[] = ['hidden' => true];
					continue;
				}
				$rules[] = ['columnId' => $id, 'column' => self::META[$id] ?? TablesText::display($column['title'] ?? ''),
					'operator' => TablesText::display($rule['operator'] ?? '')] + $text->cell($id, self::option($column, $rule['value'] ?? null));
			}
			if ($rules !== []) {
				$groups[] = $rules;
			}
		}
		// A filter Tables stored but cannot read is lost too.
		return $groups === [] ? [[['hidden' => true]]] : $groups;
	}

	/** @param object $view native view @param string $userId authenticated user UID @return array<int, array<string, mixed>> columns by id: of the whole table for who reads it, else of the view */
	private function visible(object $view, string $userId): array {
		try {
			$native = $this->columns->forTable($userId, (int)$view->getTableId());
		} catch (ToolFailure) {
			$native = $this->columns->forView($userId, (int)$view->getId());
		}
		$columns = [];
		foreach ($native as $column) {
			$data = (array)$column->jsonSerialize();
			$columns[(int)($data['id'] ?? 0)] = $data;
		}
		return $columns;
	}

	/** @param array<string, mixed>|null $column column of the rule @param mixed $value stored value @return mixed the label of the option it names, or the value itself */
	private static function option(?array $column, mixed $value): mixed {
		foreach (is_string($value) && str_starts_with($value, self::OPTION) ? (array)($column['selectionOptions'] ?? []) : [] as $option) {
			if (is_array($option) && self::OPTION . ($option['id'] ?? '') === $value) {
				return (string)($option['label'] ?? $value);
			}
		}
		return $value;
	}
}
