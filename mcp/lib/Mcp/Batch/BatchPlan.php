<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Batch;

use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * The item list every batch plan shows: how many items there are and, for each one, its zero-based index in the
 * request. Presentation only; it runs no tool and knows no module.
 */
final class BatchPlan {
	/** Most items one call may carry. */
	public const MAX_ITEMS = 30;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param list<array<string, mixed>> $items what the plan shows of each item, in request order
	 * @return array{count:int, items:list<array<string, mixed>>} the fields a module adds to its plan
	 */
	public static function fields(array $items): array {
		$indexed = [];
		foreach ($items as $index => $item) {
			$indexed[] = ['index' => $index] + $item;
		}
		return ['count' => count($indexed), 'items' => $indexed];
	}

	/**
	 * One Markdown line per item, numbered from 1 for the person.
	 *
	 * @param array<string, mixed> $plan a plan that carries {@see self::fields()}
	 * @param callable(array<string, mixed>): string $describe the item as inert Markdown, see {@see PlanText}
	 * @return list<string> the lines, in request order
	 */
	public static function lines(array $plan, callable $describe): array {
		return array_map(static fn (array $item): string => '- ' . ($item['index'] + 1) . ': ' . $describe($item), $plan['items']);
	}

	/** @param string $row a plan row without its bullet @return bool whether it is one of {@see self::lines()}, which says what the person approves */
	public static function isItem(string $row): bool {
		return preg_match('/\A\d{1,2}: /', $row) === 1;
	}
}
