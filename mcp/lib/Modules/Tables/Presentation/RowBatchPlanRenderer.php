<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Batch\BatchPlan;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * The readable body of a plan of new rows, inside the common envelope of {@see \OCA\Mcp\Mcp\Confirmation\PlanRenderer}: the
 * target, the rows it has now, one line per new row with its cells ({@see CellPlanText}), and the notes.
 */
final class RowBatchPlanRenderer {
	/**
	 * @param array<string, mixed> $plan the plan produced by CreateRowsPlan
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$target = $plan['target'] ?? null;
		if (!is_array($target) || !is_array($plan['items'] ?? null)) {
			return null;
		}
		$name = isset($target['viewId']) ? 'view ' . (int)$target['viewId'] : 'table ' . (int)($target['tableId'] ?? 0);
		$lines = [RowWriteMessages::planTarget(PlanText::code($name)),
			RowBatchMessages::planTitle(count($plan['items']), CellPlanText::value((string)($plan['tableName'] ?? ''))), '- ' . RowBatchMessages::total((int)($plan['rowsInTable'] ?? 0)),
			...BatchPlan::lines($plan, self::row(...))];
		foreach ((array)($plan['notes'] ?? []) as $note) {
			$lines[] = '- ' . PlanText::em((string)$note, 400);
		}
		return implode("\n", $lines);
	}

	/** @param array<string, mixed> $item one row of the plan @return string its cells, inert, on one line */
	private static function row(array $item): string {
		return implode('; ', array_map(static function (array $cell): string {
			$column = CellPlanText::name($cell['column'] === '' ? '#' . $cell['columnId'] : $cell['column']);
			return $column . ' ' . CellPlanText::value($cell['after']);
		}, $item['cells']));
	}
}
