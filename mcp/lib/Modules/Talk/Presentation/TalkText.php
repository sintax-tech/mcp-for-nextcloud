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
	/** Format controls marked with U+FFFD: bidi, tags, zero-width spaces and non-initial BOM; ZWNJ, ZWJ, SHY and initial BOM stay. */
	private const NON_PRESERVED_FORMAT = '/(?:(?![\x{200C}\x{200D}\x{00AD}]|\A\x{FEFF})\p{Cf})+/u';

	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * Neutralizes one single-line Talk field for the card projection.
	 *
	 * @param string $value third-party display name or short label
	 * @param int $maxLength maximum UTF-8 characters before adding an ellipsis
	 * @return string single-line plain text marking unsafe format, bidi or tag characters with U+FFFD
	 */
	public static function line(string $value, int $maxLength = self::MAX_LINE_LENGTH): string {
		$text = mb_scrub($value, 'UTF-8');
		$text = self::markFormatControls($text);
		$text = trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $text) ?? '');
		return self::cap($text, $maxLength);
	}

	/**
	 * Neutralizes one multi-line Talk message body for the card projection.
	 *
	 * @param string $value third-party message body
	 * @param int $maxLength maximum UTF-8 characters before adding an ellipsis
	 * @return string plain text keeping tabs, line feeds, ZWNJ, ZWJ, soft hyphens and an initial BOM, marking other format controls with U+FFFD
	 */
	public static function message(string $value, int $maxLength = self::MAX_MESSAGE_LENGTH): string {
		$text = mb_scrub($value, 'UTF-8');
		$text = self::markFormatControls($text);
		$text = preg_replace('/\r\n|[\r\p{Zl}\p{Zp}]/u', "\n", $text) ?? '';
		$text = preg_replace('/(?:(?![\t\n])\p{Cc})+/u', '', $text) ?? '';
		return self::cap($text, $maxLength);
	}

	/**
	 * Applies the UP-4 visible-marker rule for format controls other than joiners, soft hyphens and an initial BOM.
	 *
	 * @param string $value scrubbed UTF-8 text
	 * @return string text with non-preserved format controls replaced by U+FFFD
	 */
	private static function markFormatControls(string $value): string {
		return preg_replace(self::NON_PRESERVED_FORMAT, "\u{FFFD}", $value) ?? $value;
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
