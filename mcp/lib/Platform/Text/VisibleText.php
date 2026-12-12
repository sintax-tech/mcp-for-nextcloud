<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Text;

/** Marks invisible controls in display text while preserving ordinary text shaping. */
final class VisibleText {
	private const FORMAT_CONTROL = '(?![\x{200C}\x{200D}\x{00AD}]|\A\x{FEFF})\p{Cf}';

	/**
	 * @param string $text display value with its formatting intact
	 * @return string value with format controls marked, except joiners, soft hyphens and an initial BOM
	 */
	public static function markFormatting(string $text): string {
		return preg_replace('/(?:' . self::FORMAT_CONTROL . ')+/u', "\u{FFFD}", $text) ?? $text;
	}

	/**
	 * @param string $text untrusted plain text
	 * @param bool $multiline whether line feeds and tabs are meaningful
	 * @return string UTF-8 display text with format controls, separators and non-display control characters marked
	 */
	public static function markControls(string $text, bool $multiline = false): string {
		$controls = $multiline ? '[^\P{Cc}\n\t]' : '\p{Cc}';
		$pattern = '/(?:' . self::FORMAT_CONTROL . '|[\p{Zl}\p{Zp}]|' . $controls . ')++/u';
		return preg_replace($pattern, "\u{FFFD}", mb_scrub($text, 'UTF-8')) ?? "\u{FFFD}";
	}
}
