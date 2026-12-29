<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, RowWriteMessages, TablesSchema};
use OCA\Mcp\Modules\Tables\Writing\RowWriteRequest;

/** The arguments of tables_create_rows: one table or one view and, for each new row, the cells tables_create_row takes. */
final class CreateRowsRequest {
	/** Argument with the ordered list. */
	public const ROWS = 'rows';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @return non-empty-list<RowWriteRequest> each row as a single creation, in request order
	 * @throws ArgumentValidationException for a wrong target, a list of the wrong length or a malformed row
	 */
	public static function of(array $arguments): array {
		$rows = $arguments[self::ROWS] ?? null;
		if (!is_array($rows) || !array_is_list($rows) || $rows === [] || count($rows) > BatchPlan::MAX_ITEMS) {
			throw self::invalid(self::ROWS, RowBatchMessages::rowsRule());
		}
		$requests = [];
		foreach ($rows as $index => $row) {
			$path = BatchMessages::path(self::ROWS, $index);
			if (!is_array($row) || array_keys($row) !== ['cells']) {
				throw self::invalid($path, RowWriteMessages::cellsRule());
			}
			try {
				$requests[] = RowWriteRequest::of($row + $arguments, false);
			} catch (ArgumentValidationException $refusal) {
				['field' => $field, 'rule' => $rule] = $refusal->details();
				throw str_starts_with($field, 'cells') ? self::invalid($path . '.' . $field, $rule) : $refusal;
			}
		}
		return $requests;
	}

	/** @return array<string, mixed> the argument properties; the length of the list is checked by {@see self::of()}, whose refusal says how to go on */
	public static function properties(): array {
		$single = RowWriteRequest::schema(false)['properties'];
		return TablesSchema::columns() + [
			self::ROWS => ['type' => 'array', 'minItems' => 1, 'description' => RowBatchMessages::ROWS, 'items' => [
				'type' => 'object',
				'properties' => ['cells' => $single['cells']],
				'required' => ['cells'],
				'additionalProperties' => false,
			]],
			'confirm_shared' => $single['confirm_shared'],
			PlanState::ARGUMENT => $single[PlanState::ARGUMENT],
		];
	}

	/** @param string $path argument path of ours @param string $rule fixed rule @return ArgumentValidationException the error */
	private static function invalid(string $path, string $rule): ArgumentValidationException {
		return new ArgumentValidationException('Invalid argument: ' . $path, $path, $rule);
	}
}
