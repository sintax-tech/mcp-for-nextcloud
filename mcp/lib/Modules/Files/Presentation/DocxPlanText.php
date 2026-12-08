<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Renders the selected DOCX edit and the protected occurrences as inert Markdown. */
final class DocxPlanText {
	private function __construct() {}

	/** @param array<string,mixed> $plan DOCX preview @return list<string>|null readable lines */
	public static function lines(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null || !is_string($plan['before'] ?? null) || !is_string($plan['after'] ?? null)) {
			return null;
		}

		$lines = [
			Translator::t('Replace a passage of %s.', [PlanFormatting::bold($path)]),
			'',
			'- ' . Translator::t('Before: %s', [PlanText::quoted($plan['before'])]),
			'- ' . Translator::t('After: %s', [PlanText::quoted($plan['after'])]),
			'- ' . Translator::t('Editable DOCX occurrences: %s.', [(int)$plan['count']]),
		];
		foreach ($plan['occurrences'] as $match) {
			$marker = (int)$match['occurrence'] === ($plan['occurrence'] ?? null) ? ' ✓' : '';
			$lines[] = '- #' . (int)$match['occurrence'] . $marker . ' (' . self::location($match) . ') ' . self::context($match['context']);
		}
		foreach ($plan['uneditable_occurrences'] as $match) {
			$lines[] = '- ' . Translator::t('Protected occurrence in %s: %s %s', [
				self::location($match), self::context($match['context']),
				PlanFormatting::excerpt($match['reason']),
			]);
		}
		if ($plan['requires_occurrence'] === true) {
			$lines[] = '- ' . Translator::t('Choose a DOCX occurrence before confirming the edit.');
		}
		if ($plan['macros_preserved'] === true) {
			$lines[] = '- ' . Translator::t('Existing macros are preserved.');
		}
		if (is_string($plan['replaces']['etag'] ?? null)) {
			$lines[] = '- ETag: ' . PlanText::quoted($plan['replaces']['etag']);
		}
		if (is_string($plan['backupNote'] ?? null)) {
			$lines[] = '- ' . PlanFormatting::excerpt($plan['backupNote']);
		}
		return array_merge($lines, PlanConsequences::backup($plan), PlanConsequences::sharing($plan));
	}
	/** @param array<string,mixed> $match occurrence data @return string part and one-based byte position in its projected text */
	private static function location(array $match): string {
		return PlanFormatting::excerpt($match['part']) . ', ' . Translator::t('text byte %s', [(int)$match['text_byte']]);
	}

	/** @param array{left:string,match:string,right:string} $context bounded text window @return string escaped context with the exact occurrence emphasized */
	private static function context(array $context): string {
		$left = PlanFormatting::excerpt($context['left']);
		$right = PlanFormatting::excerpt($context['right']);
		$match = PlanText::strong($context['match']);
		if ($match === '') {
			$match = '**' . PlanText::quoted($context['match']) . '**';
		}
		return implode(' ', array_filter([$left, $match, $right], static fn (string $text): bool => $text !== ''));
	}

}
