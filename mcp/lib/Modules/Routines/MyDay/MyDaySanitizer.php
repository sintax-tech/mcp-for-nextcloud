<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\MyDay;

/**
 * Neutralizes third-party text shown in routines_my_day following the UP-4 rule: preserves ZWNJ, ZWJ,
 * soft hyphen and an initial BOM, marks other format/bidi/tag/control characters with U+FFFD instead of
 * erasing them, collapses line breaks and repeated spaces into one line, and enforces safe length caps.
 */
final class MyDaySanitizer {
	public const MAX_TITLE = 160;
	public const MAX_PREVIEW = 140;
	public const MAX_NAME = 80;

	private function __construct() {
	}

	/**
	 * Neutralizes one untrusted string for both text JSON and the chat card.
	 *
	 * @param string $value raw untrusted text
	 * @param int $maxLength maximum character count including any ellipsis
	 */
	public static function text(string $value, int $maxLength = self::MAX_TITLE): string {
		$clean = self::scrubUtf8($value);
		$clean = self::markInvisible($clean);
		$clean = (string)preg_replace('/[\r\n\t]+/u', ' ', $clean);
		$clean = (string)preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', "\u{FFFD}", $clean);
		$clean = trim((string)preg_replace('/\p{Zs}{2,}/u', ' ', $clean));
		if (mb_strlen($clean, 'UTF-8') > $maxLength) {
			$clean = rtrim(mb_substr($clean, 0, max(1, $maxLength - 1), 'UTF-8')) . '…';
		}
		return $clean;
	}

	public static function optional(?string $value, int $maxLength = self::MAX_PREVIEW): ?string {
		if ($value === null) {
			return null;
		}
		$clean = self::text($value, $maxLength);
		return $clean === '' ? null : $clean;
	}

	/** @return string|null valid 6-digit hex color or null */
	public static function color(?string $value): ?string {
		if ($value === null) {
			return null;
		}
		$trimmed = trim($value);
		return preg_match('/^#[0-9a-fA-F]{6}$/', $trimmed) === 1 ? $trimmed : null;
	}

	/**
	 * Marks format controls (\p{Cf}, including bidi and Unicode tags) with U+FFFD while preserving
	 * ZWNJ (U+200C), ZWJ (U+200D), soft hyphen (U+00AD) and a leading BOM (U+FEFF at offset 0).
	 */
	private static function markInvisible(string $value): string {
		return preg_replace('/(?:(?![\x{200C}\x{200D}\x{00AD}]|\A\x{FEFF})\p{Cf})+/u', "\u{FFFD}", $value) ?? $value;
	}

	private static function scrubUtf8(string $value): string {
		$previous = mb_substitute_character();
		mb_substitute_character(0xFFFD);
		try {
			return mb_scrub($value, 'UTF-8');
		} finally {
			mb_substitute_character($previous);
		}
	}
}
