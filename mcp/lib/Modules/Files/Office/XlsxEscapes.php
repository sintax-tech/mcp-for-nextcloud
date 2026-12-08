<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

/**
 * The `_xHHHH_` escapes of an XLSX string (ST_Xstring): Excel writes a character that XML cannot carry, such as a
 * control character, as `_x` and four hex digits and `_`, and a literal `_x` as `_x005F_x`. Decoding never makes the
 * text longer, so the bytes counted before it stay an upper bound. A surrogate pair becomes its character, and a second
 * escape is consumed only when it closes such a pair; a lone surrogate becomes U+FFFD. Control characters that come
 * out are left to {@see \OCA\Mcp\Modules\Files\Extraction\TextNeutralizer}.
 */
final class XlsxEscapes {
	/**
	 * @param string $text the stored string
	 * @return string the string Excel shows
	 */
	public static function decode(string $text): string {
		if (!str_contains($text, '_x')) {
			return $text;
		}
		// A second escape is taken only when the first is a high surrogate and the second a low one: a valid pair.
		return (string)preg_replace_callback('/_x([dD][89abAB][0-9A-Fa-f]{2})__x([dD][c-fC-F][0-9A-Fa-f]{2})_|_x([0-9A-Fa-f]{4})_/',
			static function (array $match): string {
				if (($match[3] ?? '') !== '') {
					return self::character((int)hexdec($match[3]));
				}
				return (string)mb_chr(0x10000 + (((int)hexdec($match[1]) - 0xD800) << 10) + ((int)hexdec($match[2]) - 0xDC00), 'UTF-8');
			}, $text);
	}

	/** @param int $code one UTF-16 code unit @return string its character, U+FFFD for a lone surrogate */
	private static function character(int $code): string {
		return $code >= 0xD800 && $code <= 0xDFFF ? "\u{FFFD}" : (string)mb_chr($code, 'UTF-8');
	}
}
