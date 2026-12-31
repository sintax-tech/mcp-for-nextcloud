<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

/** The checked folders of a move, batch or undo plan, as Markdown lines. */
final class FolderMovePlanText {
	/** @param array<string, mixed> $plan plan of one move @return list<string> what was verified, none when the folder needed no check */
	public static function one(array $plan): array {
		$message = is_array($plan['folderCheck'] ?? null) ? ($plan['folderCheck']['message'] ?? null) : null;
		return is_string($message) ? ['- ' . $message] : [];
	}

	/** @param array<string, mixed> $plan plan of a batch or of its undo @return list<string> one line per checked folder and the limit of the checks */
	public static function many(array $plan): array {
		$lines = [];
		foreach ((array)($plan['folderChecks'] ?? []) as $check) {
			if (is_array($check) && isset($check['from'], $check['items'])) {
				$lines[] = '- ' . PlanFormatting::path((string)$check['from']) . ' — ' . FolderMoveMessages::found((int)$check['items']);
			}
		}
		return $lines === [] ? [] : ['', ...$lines, '- ' . FolderMoveMessages::limit()];
	}
}
