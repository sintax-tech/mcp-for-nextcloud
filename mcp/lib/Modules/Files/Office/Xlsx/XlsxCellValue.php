<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;

/**
 * The value one cell receives: text (written as an inline string, sharedStrings untouched), a number or a boolean.
 * Text loses bidi overrides and control characters, keeps line breaks and tabs, and holds at most the characters
 * Excel keeps in a cell.
 */
final class XlsxCellValue {
	/** Most characters (UTF-16 code units) Excel keeps in one cell. */
	public const MAX_TEXT_UNITS = 32767;
	/** Text kind. */
	public const TEXT = 'text';
	/** Number kind. */
	public const NUMBER = 'number';
	/** Boolean kind. */
	public const BOOLEAN = 'boolean';
	/** A character outside the Char production of XML 1.0 (tab, line feed and carriage return are allowed). */
	private const NOT_XML_CHAR = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

	/**
	 * @param string $kind one of the kind constants
	 * @param string $stored what goes into the cell: the text itself, the number as xsd:double, or 1/0
	 */
	private function __construct(public readonly string $kind, public readonly string $stored) {
	}

	/**
	 * @param mixed $value the argument as JSON decoded it
	 * @return self|null the cell value, or null for any other type, invalid UTF-8, a non-finite number or a text longer
	 *                   than Excel keeps
	 */
	public static function from(mixed $value): ?self {
		if (is_bool($value)) {
			return new self(self::BOOLEAN, $value ? '1' : '0');
		}
		if (is_int($value)) {
			return new self(self::NUMBER, (string)$value);
		}
		if (is_float($value)) {
			return is_finite($value) ? new self(self::NUMBER, self::double($value)) : null;
		}
		if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
			return null;
		}
		// U+FFFE and U+FFFF are not XML characters; TextNeutralizer leaves them.
		$text = str_replace(["\u{FFFE}", "\u{FFFF}"], '', TextNeutralizer::clean($value));
		// Anything still outside the Char production of XML 1.0 would be dropped when the sheet is written: refused.
		if (preg_match(self::NOT_XML_CHAR, $text) !== 0) {
			return null;
		}
		return intdiv(strlen((string)mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) > self::MAX_TEXT_UNITS ? null : new self(self::TEXT, $text);
	}

	/** @return string what the cell shows in the plan and the receipt: the text, the number, or TRUE/FALSE */
	public function display(): string {
		return $this->kind === self::BOOLEAN ? ($this->stored === '1' ? 'TRUE' : 'FALSE') : $this->stored;
	}

	/** @return int bytes this value adds to the call, counted before any text is built */
	public function bytes(): int {
		return strlen($this->stored);
	}

	/** @param float $value finite number @return string its shortest exact decimal form */
	private static function double(float $value): string {
		if ($value == floor($value) && abs($value) < 1e15) {
			return (string)(int)$value;
		}
		$text = json_encode($value);
		return is_string($text) ? $text : (string)$value;
	}
}
