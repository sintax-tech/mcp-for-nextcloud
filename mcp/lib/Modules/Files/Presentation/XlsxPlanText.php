<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Renders the plan of files_office_xlsx_set_cells as Markdown lines: each cell before and after, then the notes. */
final class XlsxPlanText {
	/** Static rendering only. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan the plan
	 * @return list<string>|null the lines, or null when the plan lacks what they need
	 */
	public static function cells(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		$sheet = PlanFormatting::text($plan, 'sheet');
		if ($path === null || $sheet === null || !is_array($plan['cells'] ?? null)) {
			return null;
		}
		$lines = [Translator::t('Write %1$s cells in sheet %2$s of %3$s.', [count($plan['cells']), PlanFormatting::bold($sheet), PlanFormatting::bold($path)]), ''];
		foreach ($plan['cells'] as $cell) {
			if (!is_array($cell) || !is_string($cell['cell'] ?? null)) {
				return null;
			}
			$lines[] = '- ' . Translator::t('%1$s: %2$s → %3$s', [PlanText::inline($cell['cell'], 20), self::value($cell['before'] ?? null), self::value($cell['after'] ?? null)]);
		}
		foreach (['recalculation', 'macros'] as $note) {
			if (($text = PlanFormatting::text($plan, $note)) !== null) {
				$lines[] = '- ' . PlanText::inline($text, 400);
			}
		}
		return array_merge($lines, PlanConsequences::backup($plan), PlanConsequences::sharing($plan));
	}

	/** @param mixed $value a cell as the plan records it @return string how the person reads it */
	private static function value(mixed $value): string {
		if (!is_array($value) || ($value['kind'] ?? '') === 'empty') {
			return Translator::t('(empty)');
		}
		// A long value is shown by its first characters only; the ellipsis says the plan cut it.
		return PlanFormatting::quote((string)($value['value'] ?? '') . (($value['truncated'] ?? false) === true ? '…' : ''));
	}
}
