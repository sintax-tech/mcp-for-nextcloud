<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCP\Util;

/**
 * The readable body of an import plan, inside the common envelope of {@see \OCA\Mcp\Mcp\Confirmation\PlanRenderer}: the table
 * and the file, the counts, where each column goes, the first rows as Tables stores them, and everything that does not enter
 * as it is in the file. Text of the file and of the table goes through {@see PlanText}.
 */
final class ImportPlanRenderer {
	/**
	 * @param array<string, mixed> $plan plan of an import
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$target = $plan['target'] ?? null;
		if (!is_array($target) || !is_array($plan['file'] ?? null) || !is_array($plan['rows'] ?? null)) {
			return null;
		}
		$table = CellPlanText::value($target['title'] ?? '');
		$lines = [RowWriteMessages::planTarget(PlanText::code('table ' . (int)$target['tableId']) . ' ' . $table), ImportMessages::planTitle($plan['rows']['toAdd'], $table),
			self::item(ImportMessages::file(PlanText::code($plan['file']['path']), Util::humanFileSize($plan['file']['size'])))];
		if (isset($plan['file']['sheet'])) {
			$lines[] = self::item(ImportMessages::sheet(CellPlanText::value($plan['file']['sheet'])));
		}
		array_push($lines, self::item(ImportMessages::counts($plan['rows'])), self::item(RowBatchMessages::total($plan['rows']['inTable'])));
		foreach ($plan['columns'] as $column) {
			$lines[] = self::item(ImportMessages::used(PlanText::inline($column['letter']), CellPlanText::name($column['column'])));
		}
		foreach ($plan['ignored'] as $column) {
			$lines[] = self::item(ImportMessages::ignored(PlanText::inline($column['letter']), CellPlanText::name($column['title']), PlanText::inline($column['reason'])));
		}
		if ($plan['notFilled'] !== []) {
			$lines[] = self::item(ImportMessages::notFilled(implode(', ', array_map(CellPlanText::name(...), $plan['notFilled']))));
		}
		foreach ($plan['sample'] as $row) {
			$cells = array_map(static fn (array $cell): string => CellPlanText::name($cell['column']) . ' ' . CellPlanText::cell($cell), $row['cells']);
			$lines[] = self::item(ImportMessages::line($row['line']) . ': ' . implode('; ', $cells));
		}
		foreach ($plan['skipped'] as $row) {
			$lines[] = self::item(ImportMessages::skipped($row['line'], PlanText::inline($row['reason'], 400)));
		}
		$more = $plan['rows']['toSkip'] - count($plan['skipped']);
		if ($more > 0) {
			$lines[] = self::item(ImportMessages::moreSkipped($more));
		}
		foreach ($plan['differences'] as $difference) {
			$lines[] = self::item(self::difference($difference));
		}
		foreach ($plan['notes'] as $note) {
			$lines[] = '- ' . PlanText::em((string)$note, 400);
		}
		return implode("\n", $lines);
	}

	/** @param array{column:string, kind:string, count:int, examples:list<array{line:int, file:string, stored?:string}>} $difference cells of one column @return string them, inert */
	private static function difference(array $difference): string {
		$examples = implode('; ', array_map(static fn (array $cell): string => ImportMessages::example($cell['line'],
			CellPlanText::value($cell['file']) . (isset($cell['stored']) ? ' → ' . CellPlanText::value($cell['stored']) : '')), $difference['examples']));
		$column = CellPlanText::name($difference['column']);
		return $difference['kind'] === 'changed' ? ImportMessages::stored($column, $difference['count'], $examples) : ImportMessages::left($column, $difference['count'], $examples);
	}

	/** @param string $line inert text @return string one item of the list */
	private static function item(string $line): string {
		return '- ' . PlanText::item($line);
	}
}
