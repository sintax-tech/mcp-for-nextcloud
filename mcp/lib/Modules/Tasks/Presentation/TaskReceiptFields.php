<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Presentation;

/** Presents the dates and fields contained in a Tasks write receipt. */
final class TaskReceiptFields {
	/**
	 * @param array<string, mixed> $receipt decoded write receipt as returned by the module
	 * @return list<array{label:string, text:string}> localized labels and Markdown-safe values
	 */
	public static function render(array $receipt): array {
		$formatter = new TaskPlanValues(portableDates: true);
		$timeZone = $receipt['timeZone'] ?? $receipt['timezone'] ?? null;
		$zone = is_string($timeZone) && $timeZone !== '' ? $formatter->zone(['timezone' => $timeZone]) : null;
		$rows = [];
		foreach (['priority', 'percentComplete', 'categories', 'start', 'due', 'completed'] as $field) {
			$value = $formatter->value($receipt[$field] ?? null, $field, $zone);
			if ($value !== null) {
				$rows[] = ['label' => $formatter->label($field), 'text' => $value];
			}
		}
		return $rows;
	}
}
