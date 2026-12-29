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
	/** Marks of the encodings the library turns into UTF-8 before anything else, in the order it looks for them. */
	private const MARKS = ['UTF-16BE' => "\xFE\xFF", 'UTF-32BE' => "\0\0\xFE\xFF", 'UTF-32LE' => "\xFF\xFE\0\0", 'UTF-16LE' => "\xFF\xFE"];

	/** The class the reader of the library converts with. */
	private const STRINGS = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\StringHelper';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @param string $content bytes of the file @return string encoding the library takes it for, by its mark */
	private static function encoding(string $content): string {
		foreach (self::MARKS as $encoding => $mark) {
			if (str_starts_with($content, $mark)) {
				return $encoding;
			}
		}
		return 'UTF-8';
	}

	/** @param string $content bytes of the file @return bool whether they are whole characters of the encoding its mark names, or of UTF-8; what is not, the library drops or replaces without a word */
	public static function isWellFormed(string $content): bool {
		$encoding = self::encoding($content);
		return mb_check_encoding($content, $encoding) && ($encoding !== 'UTF-8' || !str_contains($content, "\0"));
	}

	/**
	 * What the library goes through while it looks for the delimiter. It joins the lines of an open quote, reads what it has so
	 * far again with each of them, drops what is in quotes, and makes a list of the characters that are left.
	 *
	 * @param string $content bytes of the file, well formed
	 * @return array{int, int} bytes of the longest list, taken as the whole file for UTF-16 and UTF-32; and bytes read again, which count in the UTF-8 the library makes of it, by its own function
	 */
	public static function effort(string $content): array {
		$length = strlen($content);
		$encoding = self::encoding($content);
		if ($encoding !== 'UTF-8') {
			return [$length, self::effort((string)(self::STRINGS)::convertEncoding($content, 'UTF-8', $encoding))[1]];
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
