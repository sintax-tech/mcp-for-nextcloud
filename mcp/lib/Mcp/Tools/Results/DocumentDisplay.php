<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools\Results;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Platform\Text\VisibleText;

/** Describes changes made to displayed document text so it is not mistaken for stored bytes. */
final class DocumentDisplay {
	/**
	 * @param array<string,mixed> $data a read result with its text and existing extraction metadata
	 * @return array<string,mixed> the display text and any literalness warning
	 */
	public static function mark(array $data, string $field = 'text'): array {
		$text = $data[$field];
		$marked = VisibleText::markControls($text, multiline: true, replacements: $replacements);
		if ($marked !== $text) {
			$data[$field] = $marked;
			$data['lossless'] = false;
			$data['lossless_reason'] ??= $replacements > 0 ? 'hidden_characters' : 'line_endings_normalized';
			if ($replacements > 0) {
				$data['literalness_notice'] = Translator::t('The text contains hidden characters marked with �. To edit, use snippets without the marker.');
			}
			if (isset($data['returned_characters'])) {
				$data['returned_characters'] = mb_strlen($marked);
			}
		}
		return $data;
	}
}
