<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/**
 * The ST_Xstring escape of SpreadsheetML text (ECMA-376 Part 1 §22.9.2.19, MS-OI29500): `_xHHHH_` stands for the UTF-16
 * code unit HHHH, so a literal `_xHHHH_` in a cell is written with its underscore escaped as `_x005F_`. Reading undoes
 * it the way Excel and Apache POI do, left to right, joining surrogate pairs, also across rich text runs.
 */
final class XlsxXstring {
	/** One escaped code unit. */
	private const ESCAPE = '/((?:_x[0-9A-Fa-f]{4}_)+)/';

	/** Static conversion only. */
	private function __construct() {
	}

	/** @param string $text the text the cell must show @return string the text as SpreadsheetML stores it */
	public static function encode(string $text): string {
		return (string)preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text);
	}

	/** @param string $stored text as SpreadsheetML stores it @return string the text the cell shows */
	public static function decode(string $stored): string {
		return self::text(self::units($stored));
	}

	/**
	 * One run of text as UTF-16 code units, its escapes decoded within the run only. Runs are joined at this level, so a
	 * surrogate pair whose halves sit in two runs is one character again.
	 *
	 * @param string $stored text of one t element, as SpreadsheetML stores it
	 * @return string its UTF-16BE code units
	 */
	public static function units(string $stored): string {
		$units = '';
		foreach ((array)preg_split(self::ESCAPE, $stored, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $segment) {
			$segment = (string)$segment;
			$units .= preg_match('/^' . trim(self::ESCAPE, '/') . '$/', $segment) === 1
				? pack('n*', ...array_map('hexdec', str_split(str_replace(['_x', '_'], '', $segment), 4)))
				: (string)mb_convert_encoding($segment, 'UTF-16BE', 'UTF-8');
		}
		return $units;
	}

	/**
	 * @param string $units UTF-16BE code units of one or more runs
	 * @return string the text in UTF-8; a lone surrogate becomes U+FFFD
	 */
	public static function text(string $units): string {
		$previous = mb_substitute_character();
		mb_substitute_character(0xFFFD);
		try {
			return (string)mb_convert_encoding($units, 'UTF-8', 'UTF-16BE');
		} finally {
			mb_substitute_character($previous);
		}
	}
}
