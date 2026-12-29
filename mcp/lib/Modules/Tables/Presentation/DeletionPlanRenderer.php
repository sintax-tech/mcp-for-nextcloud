<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * The readable body of a deletion plan, inside the common envelope of {@see \OCA\Mcp\Mcp\Confirmation\PlanRenderer}: the
 * target, every value of the row or the filter, everybody and everything that depends on the view, and the notes. Text somebody else
 * wrote goes through {@see PlanText}.
 */
final class DeletionPlanRenderer {
	/**
	 * @param array<string, mixed> $plan plan of a row or view deletion
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$target = $plan['target'] ?? null;
		if (!is_array($target)) {
			return null;
		}
		$name = isset($target['viewId']) ? 'view ' . (int)$target['viewId'] : 'table ' . (int)($target['tableId'] ?? 0);
		$name .= isset($target['rowId']) ? ', row ' . (int)$target['rowId'] : '';
		$lines = [RowWriteMessages::planTarget(PlanText::code($name) . ' ' . CellPlanText::value($target['title'] ?? ''))];
		if (isset($plan['table'])) {
			$lines[] = '- ' . PlanText::item(DeletionMessages::ofTable(CellPlanText::value($plan['table']['title'])));
		}
		foreach ($plan['values'] ?? [] as $cell) {
			$lines[] = '- ' . PlanText::item(self::column($cell) . ' ' . self::cell($cell));
		}
		foreach ($plan['filter'] ?? [] as $index => $rules) {
			$lines[] = '- ' . PlanText::item(DeletionMessages::filter($index + 1, implode('; ', array_map(static fn (array $rule): string => isset($rule['hidden'])
				? DeletionMessages::hiddenRule() : self::column($rule) . ' ' . PlanText::code($rule['operator']) . ' ' . self::cell($rule), $rules))));
		}
		foreach ($plan['sharesRemoved'] ?? [] as $share) {
			$who = self::receiver($share);
			$lines[] = '- ' . PlanText::item(match ($share['access']) {
				'lost' => DeletionMessages::losesAccess($who),
				'kept' => DeletionMessages::keepsAccess($who),
				default => DeletionMessages::mayLoseAccess($who),
			});
		}
		foreach ($plan['applications'] ?? [] as $application) {
			$lines[] = '- ' . PlanText::item(DeletionMessages::inApplication(CellPlanText::value($application['name'])));
		}
		foreach ($plan['usedBy'] ?? [] as $use) {
			$place = PlanText::code($use['type'] . ' ' . $use['id']) . ' ' . CellPlanText::value($use['title']);
			$column = CellPlanText::value($use['column']);
			$lines[] = '- ' . PlanText::item(isset($use['rows'])
				? DeletionMessages::usedByRows($place, $column, $use['rows'] . ($use['more'] ? '+' : ''))
				: DeletionMessages::usedByColumn($place, $column));
		}
		foreach ((array)($plan['notes'] ?? []) as $note) {
			$lines[] = '- ' . PlanText::em((string)$note, 400);
		}
		return implode("\n", $lines);
	}

	/** @param array{columnId:int, column:string} $cell value or rule @return string its column in bold */
	private static function column(array $cell): string {
		return CellPlanText::name($cell['column'] === '' ? '#' . $cell['columnId'] : $cell['column']);
	}

	/** @param array{value:mixed, truncated?:true, totalChars?:int} $cell value or rule @return string its value, inert, with its real size when it was cut */
	private static function cell(array $cell): string {
		$value = CellPlanText::value($cell['value']);
		return isset($cell['truncated']) ? PlanText::inexact(RowWriteMessages::longValue($value . '…', $cell['totalChars'])) : $value;
	}

	/** @param array{type:string, id?:string, name?:string} $receiver one share of the view @return string who it is, inert */
	private static function receiver(array $receiver): string {
		if (!isset($receiver['id'])) {
			return $receiver['type'] === 'link' ? DeletionMessages::publicLink() : DeletionMessages::remoteServer();
		}
		$id = PlanText::code($receiver['id']);
		$name = ($receiver['name'] ?? '') === '' || $receiver['name'] === $receiver['id'] ? $id : CellPlanText::value($receiver['name']) . ' (' . $id . ')';
		return match ($receiver['type']) {
			'group' => DeletionMessages::group($name),
			'circle' => DeletionMessages::team($name),
			default => $name,
		};
	}
}
