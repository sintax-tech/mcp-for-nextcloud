<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** The text of a CSV as it is written, which the spreadsheet library loses once it takes a cell for a number. */
final class CsvText {
	private const UTF8_MARK = "\xEF\xBB\xBF";

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * What the library goes through while it looks for the delimiter. It joins the lines of an open quote, reads what it has so
	 * far again with each of them, drops what is in quotes, and makes a list of the characters that are left.
	 *
	 * @param string $content bytes of the file
	 * @return array{int, int} bytes of the longest list, which are all of them for text that is not UTF-8, where a byte alone tells no end of a line; and bytes read again
	 */
	public static function effort(string $content): array {
		$length = strlen($content);
		if (str_contains($content, "\0") || str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
			return [$length, 0];
		}
		$longest = $line = $again = $open = 0;
		$quoted = false;
		for ($start = 0; $start < $length; $start += $piece + 1) {
			$piece = strcspn($content, "\"\n", $start);
			$line += $quoted ? 0 : $piece + 1;
			$end = $start + $piece;
			if ($end >= $length) {
				break;
			}
			if ($content[$end] === '"') {
				$quoted = ($end > 0 && $content[$end - 1] === '\\') ? $quoted : !$quoted;
				$open = $quoted ? $end : $open;
			} elseif ($quoted) {
				$again += $line + $end - $open;
			} else {
				$longest = max($longest, $line);
				$line = 0;
			}
		}
		return [max($longest, $line), $again];
	}

	/**
	 * @param string $content bytes of the file
	 * @param string $delimiter one character, as the library found it
	 * @return array<int, list<string|null>> cells by line number, as the library counts them; none for another encoding, whose numbers are then shown as the library reads them
	 */
	public static function lines(string $content, string $delimiter): array {
		if (strlen($delimiter) !== 1 || !mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
			return [];
		}
		if (str_starts_with($content, self::UTF8_MARK)) {
			$content = substr($content, strlen(self::UTF8_MARK));
		}
		// The library takes a first line such as "sep=;" as an instruction and counts from the next one.
		$content = (string)preg_replace('/\Asep=[^\r\n](\r\n|\n|\z)/i', '', $content);
		$stream = fopen('php://memory', 'r+b');
		if ($stream === false) {
			return [];
		}
		try {
			fwrite($stream, $content);
			rewind($stream);
			$lines = [];
			for ($line = 1; is_array($cells = fgetcsv($stream, null, $delimiter, '"', '\\')); $line++) {
				$lines[$line] = $cells;
			}
			return $lines;
		} finally {
			fclose($stream);
		}
	}
}
