<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\MyDay;

use OCA\Mcp\Platform\Text\VisibleText;

/** Bounds the length of display text after applying the shared text policy. */
final class MyDaySanitizer {
	public const MAX_TITLE = 160;
	public const MAX_PREVIEW = 140;
	public const MAX_NAME = 80;

	/**
	 * @param string $value display text from a source
	 * @param int $maxLength maximum Unicode characters including the ellipsis
	 * @param bool $multiline whether LF and TAB remain display characters
	 * @return string bounded text with controls marked by the shared policy
	 */
	public static function text(string $value, int $maxLength = self::MAX_TITLE, bool $multiline = false): string {
		$marked = VisibleText::markControls($value, multiline: $multiline);
		if (mb_strlen($marked, 'UTF-8') <= $maxLength) {
			return $marked;
		}
		return mb_substr($marked, 0, $maxLength - 1, 'UTF-8') . '…';
	}

	/**
	 * @param string|null $value optional display text from a source
	 * @param int $maxLength maximum Unicode characters including the ellipsis
	 * @param bool $multiline whether LF and TAB remain display characters
	 * @return string|null bounded display text, or null for a missing or empty value
	 */
	public static function optional(?string $value, int $maxLength = self::MAX_PREVIEW, bool $multiline = false): ?string {
		return $value === null || $value === '' ? null : self::text($value, $maxLength, $multiline);
	}

	/**
	 * @param string|null $value calendar color from a source
	 * @return string|null the original six-digit hexadecimal color, or null
	 */
	public static function color(?string $value): ?string {
		return $value !== null && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) === 1 ? $value : null;
	}
}
