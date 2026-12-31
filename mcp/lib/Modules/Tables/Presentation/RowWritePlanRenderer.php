<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Tables\Writing\RowWritePlan;

/**
 * The readable body of a row write plan, inside the common envelope of {@see \OCA\Mcp\Mcp\Confirmation\PlanRenderer}: the target,
 * then one line per cell with its column and the value before and after. When the plan changed, each numeric limit
 * follows on its own line. Every column title and value is text somebody else wrote and goes through {@see PlanText},
 * so none of it reads as Markdown or HTML or opens a line. The chat has every name and value exactly ({@see CellPlanText});
 * a stored value too long to
 * be read whole says so with its size. The card marks a line with one it cuts or flattens, and then sends the answer to the chat.
 */
final class RowWritePlanRenderer {
	/**
	 * The Markdown body of a plan.
	 *
	 * @param array<string, mixed> $plan the plan produced by RowWritePlan
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$target = $plan['target'] ?? null;
		if (!is_array($target) || !is_array($plan['cells'] ?? null)) {
			return null;
		}
		$name = isset($target['viewId']) ? 'view ' . (int)$target['viewId'] : 'table ' . (int)($target['tableId'] ?? 0);
		if (isset($target['rowId'])) {
			$name .= ', row ' . (int)$target['rowId'];
		}
		$lines = [RowWriteMessages::planTarget(PlanText::code($name))];
		foreach ($plan['cells'] as $cell) {
			if (!is_array($cell)) {
				continue;
			}
			$column = CellPlanText::name((string)($cell['column'] ?? '') === '' ? '#' . (int)($cell['columnId'] ?? 0) : (string)$cell['column']);
			$before = array_key_exists('before', $cell) ? CellPlanText::cell(['value' => $cell['before']] + (array)($cell['beforeCut'] ?? [])) : '—';
			$lines[] = '- ' . PlanText::item(RowWriteMessages::planCell($column, $before, CellPlanText::value($cell['after'] ?? null)));
		}
		foreach ((array)($plan['notes'] ?? []) as $note) {
			if (is_string($note)) {
				$lines[] = '- ' . PlanText::em($note);
			}
		}
		foreach (RowWritePlanNotice::lines($plan) as $line) {
			$lines[] = $line;
		}
		return implode("\n", $lines);
	}
}
