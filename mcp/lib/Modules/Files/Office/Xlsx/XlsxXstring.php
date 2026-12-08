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
 * it the way Excel and Apache POI do, left to right, joining surrogate pairs.
 */
final class XlsxXstring {
	/** One escaped code unit. */
	private const ESCAPE = '/(?:_x[0-9A-Fa-f]{4}_)+/';

	/** Static conversion only. */
	private function __construct() {
	}

	/** @param string $text the text the cell must show @return string the text as SpreadsheetML stores it */
	public static function encode(string $text): string {
		return (string)preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text);
	}

	/** @param string $stored text as SpreadsheetML stores it @return string the text the cell shows */
	public static function decode(string $stored): string {
		return (string)preg_replace_callback(self::ESCAPE, static function (array $match): string {
			$units = array_map('hexdec', str_split(str_replace(['_x', '_'], '', $match[0]), 4));
			return (string)mb_convert_encoding(pack('n*', ...$units), 'UTF-8', 'UTF-16BE');
		}, $stored);
	}
}
