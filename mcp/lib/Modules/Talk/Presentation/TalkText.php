<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

/** Neutralizes third-party Talk text for the read-only chat card while keeping natural shaping characters. */
final class TalkText {
	/** Maximum characters kept for single-line labels such as conversation or author names. */
	public const MAX_LINE_LENGTH = 200;
	/** Maximum characters kept for one message body in the view projection. */
	public const MAX_MESSAGE_LENGTH = 1000;

	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * Neutralizes one single-line Talk field for the card projection.
	 *
	 * @param string $value third-party display name or short label
	 * @param int $maxLength maximum UTF-8 characters before adding an ellipsis
	 * @return string single-line plain text keeping joiners, soft hyphen and an initial BOM while marking unsafe controls with U+FFFD
	 */
	public static function line(string $value, int $maxLength = self::MAX_LINE_LENGTH): string {
		$text = VisibleText::markControls($value, multiline: true);
		$bom = str_starts_with($text, "\u{FEFF}") ? "\u{FEFF}" : '';
		$rest = $bom !== '' ? substr($text, strlen($bom)) : $text;
		$rest = trim(preg_replace('/[\t\n\p{Zs}]+/u', ' ', $rest) ?? '', ' ');
		return self::cap($bom . $rest, $maxLength);
	}

	/**
	 * Neutralizes one multi-line Talk message body for the card projection.
	 *
	 * @param string $value third-party message body
	 * @param int $maxLength maximum UTF-8 characters before adding an ellipsis
	 * @return string plain text keeping tabs, line feeds, ZWNJ, ZWJ, soft hyphens and an initial BOM, marking other controls with U+FFFD
	 */
	public static function message(string $value, int $maxLength = self::MAX_MESSAGE_LENGTH): string {
		return self::cap(VisibleText::markControls($value, multiline: true), $maxLength);
	}

	/**
	 * Caps text to the configured UTF-8 character ceiling.
	 *
	 * @param string $text neutralized UTF-8 string
	 * @param int $maxLength maximum characters before adding an ellipsis
	 * @return string bounded text
	 */
	private static function cap(string $text, int $maxLength): string {
		if ($maxLength < 1 || mb_strlen($text, 'UTF-8') <= $maxLength) {
			return $text;
		}
		return mb_substr($text, 0, $maxLength, 'UTF-8') . '…';
	}
}
