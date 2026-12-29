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
 * target, the rows it has now, one line per new row with its cells, and the notes. The text of the
 * chat has every value exactly, between quotes and with escapes when it has line breaks, tabs, repeated spaces or hidden
 * characters. The card shows such a value on one line, cuts one above what its line holds, and then sends the answer to the
 * chat.
 */
final class RowBatchPlanRenderer {
	/** Characters of a value shown on the card; not less than the bytes of a card line. */
	private const SHOWN = 1200;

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
		$lines = [RowWriteMessages::planTarget(PlanText::code($name)), '- ' . RowBatchMessages::total((int)($plan['rowsInTable'] ?? 0)),
			...BatchPlan::lines($plan, self::row(...))];
		foreach ((array)($plan['notes'] ?? []) as $note) {
			$lines[] = '- ' . PlanText::em((string)$note, 400);
		}
		return implode("\n", $lines);
	}

	/** @param array<string, mixed> $item one row of the plan @return string its cells, inert, on one line */
	private static function row(array $item): string {
		return implode('; ', array_map(static function (array $cell): string {
			$column = PlanText::strong($cell['column'] === '' ? '#' . $cell['columnId'] : $cell['column']);
			return $column . ' ' . self::value($cell['after']);
		}, $item['cells']));
	}

	/** @param mixed $value cell value @return string the value, inert */
	private static function value(mixed $value): string {
		if ($value === null || $value === '' || $value === []) {
			return RowWriteMessages::emptyValue();
		}
		$text = is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!PlanText::onCard()) {
			// A value that starts with a quotation mark is quoted too, or it could pass for the quoted form of another one.
			return str_starts_with($text, '"') ? PlanText::quoted($text, preserveShaping: true) : PlanText::identifier($text);
		}
		$length = mb_strlen($text);
		if ($length > self::SHOWN) {
			return PlanText::inexact(RowWriteMessages::longValue(PlanText::inline(mb_substr($text, 0, self::SHOWN), self::SHOWN), $length));
		}
		$shown = PlanText::inline($text, self::SHOWN);
		return PlanText::isPlain($text) ? $shown : PlanText::inexact($shown);
	}
}
