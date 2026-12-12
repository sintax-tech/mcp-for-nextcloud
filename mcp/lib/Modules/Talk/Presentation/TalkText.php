<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

/** Neutralizes third-party Talk text for the read-only chat card while keeping natural shaping characters. */
final class TalkText {
	/** Maximum characters kept for single-line labels such as conversation or author names. */
	public const MAX_LINE_LENGTH = 200;
	/** Maximum characters kept for one message body in the view projection. */
	public const MAX_MESSAGE_LENGTH = 1000;
	/** Unsafe Cc (other than tab/LF) and non-preserved Cf (bidi, tags, ZWSP, non-initial BOM) marked with U+FFFD. */
	private const UNSAFE_CONTROLS = '/(?:(?![\t\n])\p{Cc}|(?![\x{200C}\x{200D}\x{00AD}]|\A\x{FEFF})\p{Cf})+/u';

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
		$text = self::markUnsafeControls($value);
		$bom = str_starts_with($text, "\u{FEFF}") ? "\u{FEFF}" : '';
		$rest = $bom !== '' ? substr($text, strlen($bom)) : $text;
		$rest = trim(preg_replace('/[\t\n\p{Zs}]+/u', ' ', $rest) ?? '', ' ');
		return self::cap($rest === '' ? '' : $bom . $rest, $maxLength);
	}

	/**
	 * Neutralizes one multi-line Talk message body for the card projection.
	 *
	 * @param string $value third-party message body
	 * @param int $maxLength maximum UTF-8 characters before adding an ellipsis
	 * @return string plain text keeping tabs, line feeds, ZWNJ, ZWJ, soft hyphens and an initial BOM, marking other controls with U+FFFD
	 */
	public static function message(string $value, int $maxLength = self::MAX_MESSAGE_LENGTH): string {
		return self::cap(self::markUnsafeControls($value), $maxLength);
	}

	/**
	 * Normalizes line breaks and replaces disallowed Cc and Cf runs with U+FFFD without dropping them.
	 *
	 * @param string $value raw third-party text
	 * @return string text with tabs, line feeds, joiners, soft hyphen and initial BOM preserved and other controls marked
	 */
	private static function markUnsafeControls(string $value): string {
		$text = mb_scrub($value, 'UTF-8');
		$text = preg_replace('/\r\n|[\r\p{Zl}\p{Zp}]/u', "\n", $text) ?? '';
		return preg_replace(self::UNSAFE_CONTROLS, "\u{FFFD}", $text) ?? $text;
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
