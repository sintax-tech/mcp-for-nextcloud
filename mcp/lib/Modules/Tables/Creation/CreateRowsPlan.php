<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\RowBatchReader;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, TablesMessages, TablesText};
use OCA\Mcp\Modules\Tables\Writing\{RowCellRefusal, RowWritePlan, RowWritePrepared, RowWriteRequest};

/**
 * Checks a whole list of new rows and signs it with the total of rows the table has, without writing. One row that cannot
 * be created refuses the whole list, before the actor is asked.
 */
final class CreateRowsPlan {
	/** Tool whose plan is signed. */
	public const TOOL = 'tables_create_rows';

	/**
	 * @param CreateRowsCheck $check the checks of each row
	 * @param RowBatchReader $reader title and total of the table
	 * @param RowWritePlan $plans target and notes, as the plan of one row shows them
	 * @param PlanState $states the instance's plan states
	 */
	public function __construct(private CreateRowsCheck $check, private RowBatchReader $reader, private RowWritePlan $plans, private PlanState $states) {
	}

	/**
	 * @param non-empty-list<RowWriteRequest> $requests the rows
	 * @param string $userId authenticated user UID
	 * @return int the table they go to, once the first row passes its checks
	 */
	public function tableId(array $requests, string $userId): int {
		return $this->row($requests, 0, $userId)['prepared']->target->tableId;
	}

	/**
	 * @param non-empty-list<RowWriteRequest> $requests the rows
	 * @param string $userId authenticated user UID
	 * @return array{plan:array<string, mixed>, rows:non-empty-list<array{request:RowWriteRequest, prepared:RowWritePrepared, state:string}>, labels:list<string>, name:string}
	 *         the signed plan and what its confirmed call compares every row with
	 */
	public function build(array $requests, string $userId): array {
		$rows = [];
		foreach (array_keys($requests) as $index) {
			$rows[] = $this->row($requests, $index, $userId);
		}
		self::assertUniqueInList($rows);
		$first = $rows[0]['prepared'];
		$total = $this->reader->total($first->target->tableId, array_column($first->cells, 'columnId'), $userId);
		$name = $this->reader->title($first->target, $userId);
		$items = array_map(static fn (array $row): array => ['cells' => self::cells($row['prepared'])], $rows);
		$equal = self::equalRows($rows);
		$plan = [
			'action' => self::TOOL,
			'title' => RowBatchMessages::planTitle(count($rows), TablesText::display($name)),
			'target' => $this->plans->target($first),
		] + BatchPlan::fields($items) + [
			'rowsInTable' => $total,
			'notes' => [...self::notes($first), BatchMessages::notAtomic()],
			'message' => RowBatchMessages::plan(),
			PlanState::ARGUMENT => $this->states->of(self::TOOL, $userId, ['rows' => array_column($rows, 'state'), 'name' => $name, 'total' => $total]),
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		] + ($first->target->ownedByCaller ? [] : ['shared' => true]);
		if ($equal !== []) {
			$plan['warnings'] = [['message' => RowBatchMessages::equalRows($equal)]];
		}
		return ['plan' => $plan, 'rows' => $rows, 'labels' => array_map(self::label(...), $items), 'name' => $name];
	}

	/** @param array<string, mixed> $plan the plan of what is there now @return array<string, mixed> the same plan, saying that it replaces the approved one */
	public static function replacing(array $plan): array {
		return ['warnings' => [['message' => RowBatchMessages::changed()], ...($plan['warnings'] ?? [])]] + $plan;
	}

	/** @param RowWritePrepared $prepared any row of the list @return list<string> the notes its table or view calls for */
	public static function notes(RowWritePrepared $prepared): array {
		// The unique values were already checked, so the note that Tables checks them later does not apply to a list.
		return array_map(RowWritePlan::noteText(...), array_values(array_diff(RowWritePlan::notes($prepared), [RowWritePlan::NOTE_UNIQUE])));
	}

	/**
	 * @param non-empty-list<RowWriteRequest> $requests the rows
	 * @param int $index the one to check
	 * @param string $userId authenticated user UID
	 * @return array{request:RowWriteRequest, prepared:RowWritePrepared, state:string} the checked row
	 * @throws ToolFailure naming the row when the refusal is about its cells; one about the table or view stays as it is
	 */
	private function row(array $requests, int $index, string $userId): array {
		try {
			return $this->check->row($requests[$index], $userId);
		} catch (RowCellRefusal $refusal) {
			throw self::refused($index, $refusal->getMessage());
		}
	}

	/**
	 * Refuses the same value twice in a unique column, whether it comes from a cell, from the hidden values a view fills in
	 * or from the default Tables reads for a cell without a value, the empty text included, whatever the order of the rows.
	 * Letter case and trailing spaces are ignored, since a database may hold such values as equal: the list is refused whole
	 * rather than written in part. Rows that only share the default are allowed, as Tables allows them one by one.
	 *
	 * @param list<array{prepared:RowWritePrepared, ...}> $rows checked rows
	 */
	private static function assertUniqueInList(array $rows): void {
		$given = $byDefault = [];
		foreach ($rows as $index => ['prepared' => $prepared]) {
			$hidden = $prepared->uniqueDefaults();
			$cells = array_filter(array_column($prepared->cells, 'effect', 'columnId'), is_string(...));
			foreach ($prepared->target->columns as $columnId => $column) {
				$value = $cells[$columnId] ?? $column['textDefault'] ?? null;
				if (!($column['textUnique'] ?? false) || !is_string($value) || isset($hidden[$columnId])) {
					continue;
				}
				$key = self::uniqueKey($columnId, $value);
				$earlier = $given[$key] ?? (isset($cells[$columnId]) ? $byDefault[$key] ?? null : null);
				if ($earlier !== null) {
					throw self::refused($index, RowBatchMessages::valueRepeated($earlier));
				}
				if (isset($cells[$columnId])) {
					$given[$key] = $index;
				} else {
					$byDefault[$key] ??= $index;
				}
			}
			foreach ($hidden as $columnId => $value) {
				$key = self::uniqueKey($columnId, $value);
				if (isset($given[$key]) || isset($byDefault[$key])) {
					throw self::refused($index, RowBatchMessages::hiddenValueTaken());
				}
				$given[$key] = $index;
			}
		}
	}

	/** @param int $columnId unique column @param string $value its text @return string the same for values a database may hold as equal */
	private static function uniqueKey(int $columnId, string $value): string {
		return $columnId . ':' . mb_convert_case(rtrim($value, ' '), MB_CASE_FOLD, 'UTF-8');
	}

	/** @param list<array{prepared:RowWritePrepared, ...}> $rows checked rows @return list<list<int>> positions of the rows with the same cells */
	private static function equalRows(array $rows): array {
		$groups = [];
		foreach ($rows as $index => ['prepared' => $prepared]) {
			$cells = array_column($prepared->cells, 'effect', 'columnId');
			ksort($cells);
			$groups[json_encode($cells, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE)][] = $index;
		}
		return array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
	}

	/** @param RowWritePrepared $prepared checked row @return list<array{columnId:int, column:string, after:mixed}> its cells, as the plan of one row shows them */
	private static function cells(RowWritePrepared $prepared): array {
		return array_map(static fn (array $cell): array => ['columnId' => $cell['columnId'],
			'column' => TablesText::display($prepared->target->columns[$cell['columnId']]['title'] ?? ''), 'after' => $cell['effect']], $prepared->cells);
	}

	/** @param array{cells:list<array{after:mixed, ...}>} $item row of the plan @return string its first values, by which a person knows it */
	private static function label(array $item): string {
		$values = [];
		foreach ($item['cells'] as ['after' => $value]) {
			if ($value !== null && $value !== '' && $value !== []) {
				$values[] = is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			}
		}
		$label = implode(', ', array_slice($values, 0, 3));
		return mb_strlen($label) > 80 ? mb_substr($label, 0, 80) . '…' : $label;
	}

	/** @param int $index row @param string $reason client-safe reason @return ToolFailure refusal of the whole list */
	private static function refused(int $index, string $reason): ToolFailure {
		return new ToolFailure(BatchMessages::refused(CreateRowsRequest::ROWS, $index, $reason));
	}
}
