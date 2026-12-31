<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, TablesText};

/** A cell of the file and the value Tables keeps for it, as a person reads them. */
final class ImportedText {
	/** Characters shown of a value in a list of differences. */
	private const SHORT = 120;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @param array<string, mixed> $column column of the table @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell @return string what the file holds; for a text, a date, a yes or no and a number with leading zeros, as a spreadsheet shows it */
	public static function source(array $column, array $cell): string {
		return $cell['text'] !== null && (is_bool($cell['value']) || $cell['date'] || $column['type'] === 'text' || self::padded($cell)) ? $cell['text'] : (string)$cell['value'];
	}

	/** @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell @return bool whether a person sees zeros a number does not keep, as in a code */
	private static function padded(array $cell): bool {
		return preg_match('/^\s*[+-]?0\d/', (string)$cell['text']) === 1;
	}

	/** @param array<string, mixed> $column column of the table @param mixed $value stored value @return string the value as the column shows it */
	public static function stored(array $column, mixed $value): string {
		if ($column['type'] === 'selection' && $column['subtype'] === 'check') {
			return $value === 'true' ? ImportMessages::yes() : ImportMessages::no();
		}
		if ($column['type'] === 'selection') {
			$labels = array_column((array)($column['selectionOptions'] ?? []), 'label', 'id');
			return implode(', ', array_map(static fn (mixed $id): string => (string)($labels[(int)$id] ?? $id), (array)$value));
		}
		if ($column['type'] === 'relation') {
			return ImportMessages::relatedRow((int)$value);
		}
		if ($column['type'] === 'text' && $column['subtype'] === 'link' && is_string($value)) {
			$link = json_decode($value, true);
			return is_array($link) ? (string)($link['value'] ?? '') : $value;
		}
		if ($column['type'] === 'number' && is_numeric($value)) {
			return self::number($column, $value) . (($column['numberSuffix'] ?? '') === '%' ? ' %' : '');
		}
		return is_scalar($value) ? (string)$value : (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/** @param array<string, mixed> $column number column @param int|float|string $value stored value @return int|float the number every reading of the row gives: rounded to the decimals of the column, or cut to a whole number without any */
	private static function number(array $column, int|float|string $value): int|float {
		$decimals = (int)($column['numberDecimals'] ?? 0);
		return $decimals === 0 ? (int)$value : round((float)$value, $decimals);
	}

	/** @param array<string, mixed> $column column of the table @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell @param mixed $value stored value @return bool whether a person would read another value in the table than in the file */
	public static function differs(array $column, array $cell, mixed $value): bool {
		$raw = is_string($cell['value']) ? trim($cell['value']) : $cell['value'];
		return match ((string)$column['type']) {
			'datetime' => !$cell['date'] && $raw !== $value,
			'number' => self::padded($cell) || abs((float)$value - self::number($column, $value)) > 1e-9 || (($column['numberSuffix'] ?? '') === '%' ? !str_contains((string)$cell['text'], '%')
				: !is_numeric($raw) || abs((float)$raw - (float)$value) > 1e-9),
			'selection' => $column['subtype'] === 'check'
				? !in_array(mb_strtoupper(trim((string)$cell['text'])), $value === 'true' ? ['TRUE', '1'] : ['FALSE', '0'], true)
				: self::labels((string)$raw) !== self::labels(self::stored($column, $value)),
			// A related row is found by its label, or by its number when no label fits.
			'relation' => is_numeric($raw),
			'text' => $cell['text'] !== self::stored($column, $value),
			default => false,
		};
	}

	/** @param array<string, mixed> $column column of the table @param mixed $planned value the plan says Tables keeps @param mixed $stored value read back @return bool whether they are the same one */
	public static function same(array $column, mixed $planned, mixed $stored): bool {
		$empty = static fn (mixed $value): bool => $value === null || $value === '' || $value === [];
		if ($empty($planned) || $empty($stored)) {
			return $empty($planned) && $empty($stored);
		}
		if ($column['type'] === 'number') {
			return is_numeric($planned) && is_numeric($stored) && abs(self::number($column, $planned) - self::number($column, $stored)) < 1e-9;
		}
		if ($column['type'] === 'selection') {
			// Tables keeps several choices in the order of the options.
			return self::labels(self::stored($column, $planned)) === self::labels(self::stored($column, $stored));
		}
		return self::stored($column, $planned) === self::stored($column, $stored);
	}

	/** @param string $text value @return string start of it, without hidden characters */
	public static function short(string $text): string {
		$shown = TablesText::display($text);
		return mb_strlen($shown) > self::SHORT ? mb_substr($shown, 0, self::SHORT) . '…' : $shown;
	}

	/** @param string $text labels separated by commas @return list<string> the same, in order */
	private static function labels(string $text): array {
		$labels = array_map(trim(...), explode(',', $text));
		sort($labels);
		return $labels;
	}
}
