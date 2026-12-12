<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Renders the recorded Files editing plan as Markdown lines. */
final class EditingPlanText {
	/**
	 * @return list<string>|null
	 * @param string $tool tool
	 * @param array<string, mixed> $plan plan
	 */
	public static function content(string $tool, array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null || !isset($plan['diff']) || !is_string($plan['diff'])) {
			return null;
		}
		$lines = [$tool === 'files_edit'
			? Translator::t('Overwrite the content of %s with the new text.', [PlanFormatting::path($path)])
			: Translator::t('Replace a passage of %s.', [PlanFormatting::path($path)]), ''];
		[$removed, $added] = self::changes($plan['diff']);
		if ($removed === [] && $added === []) {
			$lines[] = '- ' . Translator::t('The text does not change.');
		} else {
			$lines[] = '- ' . Translator::t('Lines removed: %s; lines added: %s.', [count($removed), count($added)]);
			if ($removed !== []) {
				$lines[] = '- ' . Translator::t('Before: %s', [PlanFormatting::quote(implode(' ', $removed))]);
			}
			if ($added !== []) {
				$lines[] = '- ' . Translator::t('After: %s', [PlanFormatting::quote(implode(' ', $added))]);
			}
		}
		$size = $plan['size'] ?? null;
		if (is_array($size) && isset($size['before'], $size['after'])) {
			$lines[] = '- ' . Translator::t('Size: %s → %s', [PlanFormatting::bytes((int)$size['before']), PlanFormatting::bytes((int)$size['after'])]);
		}
		return array_merge($lines, PlanConsequences::backup($plan), PlanConsequences::sharing($plan));
	}

	/**
	 * The plan of files_replace_base64: the file replaced whole, its size before and after, and the limit.
	 *
	 * @return list<string>|null
	 * @param array<string, mixed> $plan plan
	 */
	public static function replaceBase64(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		$lines = [Translator::t('Replace the file %s with the new content you send.', [PlanFormatting::bold($path)]), ''];
		$before = is_array($plan['replaces'] ?? null) && isset($plan['replaces']['size']) ? (int)$plan['replaces']['size'] : null;
		$after = isset($plan['size']) && is_numeric($plan['size']) ? (int)$plan['size'] : null;
		if ($before !== null && $after !== null) {
			$lines[] = '- ' . Translator::t('Size: %s \u2192 %s', [PlanFormatting::bytes($before), PlanFormatting::bytes($after)]);
		}
		if (isset($plan['maxBytes'])) {
			$lines[] = '- ' . Translator::t('The file can weigh up to %s.', [PlanFormatting::bytes((int)$plan['maxBytes'])]);
		}
		return array_merge($lines, PlanConsequences::backup($plan), PlanConsequences::sharing($plan));
	}

	/**
	 * @param string $diff unified diff
	 * @return array{list<string>, list<string>} removed and added lines, without the markers
	 */
	private static function changes(string $diff): array {
		$removed = [];
		$added = [];
		foreach (explode("\n", $diff) as $line) {
			if (str_starts_with($line, '---') || str_starts_with($line, '+++')) {
				continue;
			}
			if (str_starts_with($line, '-')) {
				$removed[] = trim(substr($line, 1));
			} elseif (str_starts_with($line, '+')) {
				$added[] = trim(substr($line, 1));
			}
		}
		return [array_values(array_filter($removed, 'strlen')), array_values(array_filter($added, 'strlen'))];
	}
}
