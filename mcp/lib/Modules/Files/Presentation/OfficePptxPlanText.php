<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Renders the PPTX replacement plan (single target or ambiguous occurrence list) as inert Markdown lines. */
final class OfficePptxPlanText {
	/** Static renderer only. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan plan returned by ReplacePptxPreview
	 * @return list<string>|null Markdown lines, or null when required fields are missing
	 */
	public static function replace(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		if (($plan['ambiguous'] ?? false) === true) {
			return self::ambiguous($path, $plan);
		}
		if (!isset($plan['slide'], $plan['shape'], $plan['before'], $plan['after'])
			|| !is_int($plan['slide']) || !is_string($plan['shape'])
			|| !is_string($plan['before']) || !is_string($plan['after'])) {
			return null;
		}
		$location = ($plan['location'] ?? 'slide') === 'notes'
			? Translator::t('Speaker notes of slide %s', [(string)$plan['slide']])
			: Translator::t('Slide %s', [(string)$plan['slide']]);
		$lines = [
			Translator::t('Replace text in presentation %s.', [PlanFormatting::bold($path)]),
			'',
			'- ' . Translator::t('Location: %s — %s', [$location, PlanFormatting::bold($plan['shape'])]),
		];
		if (isset($plan['occurrence'], $plan['total_occurrences'])
			&& is_int($plan['occurrence']) && is_int($plan['total_occurrences']) && $plan['total_occurrences'] > 1) {
			$lines[] = '- ' . Translator::t('Occurrence: %s of %s', [(string)$plan['occurrence'], (string)$plan['total_occurrences']]);
		}
		$before = is_string($plan['context_before'] ?? null) ? $plan['context_before'] : $plan['before'];
		$after = is_string($plan['context_after'] ?? null) ? $plan['context_after'] : $plan['after'];
		$lines[] = '- ' . Translator::t('Before: %s', [PlanFormatting::quote($before)]);
		$lines[] = '- ' . Translator::t('After: %s', [PlanFormatting::quote($after)]);
		$size = $plan['size'] ?? null;
		if (is_array($size) && isset($size['before'], $size['after'])) {
			$lines[] = '- ' . Translator::t('Size: %s → %s', [PlanFormatting::bytes((int)$size['before']), PlanFormatting::bytes((int)$size['after'])]);
		}
		if (($plan['macros'] ?? false) === true) {
			$lines[] = '- ' . OfficePptxMessages::macrosPreserved();
		}
		return array_merge($lines, PlanConsequences::backup($plan), PlanConsequences::sharing($plan));
	}

	/**
	 * @param string $path target presentation path
	 * @param array<string, mixed> $plan ambiguous plan carrying occurrences
	 * @return list<string>|null Markdown lines, or null when occurrences are missing
	 */
	private static function ambiguous(string $path, array $plan): ?array {
		$items = $plan['occurrences'] ?? null;
		if (!is_array($items) || $items === []) {
			return null;
		}
		$lines = [
			Translator::t('Multiple occurrences found in presentation %s; choose one before replacing.', [PlanFormatting::bold($path)]),
			'',
		];
		foreach ($items as $item) {
			if (!is_array($item) || !isset($item['occurrence'], $item['slide'], $item['shape'], $item['context'])
				|| !is_int($item['occurrence']) || !is_int($item['slide'])
				|| !is_string($item['shape']) || !is_string($item['context'])) {
				return null;
			}
			$place = ($item['location'] ?? 'slide') === 'notes'
				? Translator::t('Speaker notes of slide %s', [(string)$item['slide']])
				: Translator::t('Slide %s', [(string)$item['slide']]);
			$variant = $item['variant'] ?? null;
			if ($variant === 'choice' || $variant === 'fallback') {
				$place .= ' · ' . ucfirst($variant);
			}
			$lines[] = '- ' . Translator::t('#%s — %s (%s): %s', [
				(string)$item['occurrence'],
				$place,
				PlanFormatting::bold($item['shape']),
				PlanFormatting::quote($item['context']),
			]);
		}
		if (($plan['macros'] ?? false) === true) {
			$lines[] = '- ' . OfficePptxMessages::macrosPreserved();
		}
		return $lines;
	}
}
