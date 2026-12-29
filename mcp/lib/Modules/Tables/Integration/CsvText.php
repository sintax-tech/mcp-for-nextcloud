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
