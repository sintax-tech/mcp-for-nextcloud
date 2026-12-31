<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Text;

/** Marks invisible controls in display text while preserving ordinary text shaping. */
final class VisibleText {
	public const MARKER = "\u{FFFD}";
	private const FORMAT_CONTROL = '(?![\x{200C}\x{200D}\x{00AD}]|\A\x{FEFF})\p{Cf}';
	private const VARIATION = '[\x{FE00}-\x{FE0F}]';
	private const BASE = '[\p{L}\p{N}\p{S}#*]';
	private const UNSAFE_SELECTORS = '[\x{E0100}-\x{E01EF}]|(?<!' . self::BASE . ')' . self::VARIATION
		. '|' . self::VARIATION . '(?=' . self::VARIATION . ')';

	/**
	 * @param string $character one source character
	 * @return bool whether a variation selector can immediately follow the character
	 */
	public static function isVariationBase(string $character): bool {
		return preg_match('/\A' . self::BASE . '\z/u', $character) === 1;
	}

	/**
	 * @param string $text display value with its formatting intact
	 * @return string value with format controls marked, except joiners, soft hyphens and an initial BOM
	 */
	public static function markFormatting(string $text): string {
		return preg_replace('/(?:' . self::FORMAT_CONTROL . '|' . self::UNSAFE_SELECTORS . ')++/u', self::MARKER, $text) ?? $text;
	}

	/**
	 * @param string $text untrusted plain text
	 * @param bool $multiline whether line feeds and tabs are meaningful
	 * @param int|null $replacements number of control runs replaced, distinct from newline normalization
	 * @param bool $preserveLineEndings keep the exact CR and LF bytes of a displayed document
	 * @return string UTF-8 display text with format controls, separators and non-display control characters marked
	 */
	public static function markControls(string $text, bool $multiline = false, ?int &$replacements = null, bool $preserveLineEndings = false): string {
		if ($multiline && !$preserveLineEndings) {
			$text = self::normalizeLines($text);
		}
		$controls = $preserveLineEndings ? '[^\P{Cc}\r\n\t]' : ($multiline ? '[^\P{Cc}\n\t]' : '\p{Cc}');
		$pattern = '/(?:' . self::FORMAT_CONTROL . '|[\p{Zl}\p{Zp}]|' . $controls . '|' . self::UNSAFE_SELECTORS . ')++/u';
		$marked = preg_replace($pattern, self::MARKER, $text, -1, $replacements);
		if ($marked !== null) {
			return $marked;
		}
		if (preg_last_error() !== PREG_BAD_UTF8_ERROR) {
			$replacements = 1;
			return self::MARKER;
		}
		$substitute = mb_substitute_character();
		mb_substitute_character(0xFFFD);
		try {
			return preg_replace($pattern, self::MARKER, mb_scrub($text, 'UTF-8'), -1, $replacements) ?? self::MARKER;
		} finally {
			mb_substitute_character($substitute);
		}
	}

	/**
	 * Escapes hidden characters left in an already encoded JSON response, preserving every decoded value.
	 * C0 characters in string values are already escaped by json_encode, while DEL needs an explicit escape.
	 */
	public static function escapeJson(string $json): string {
		// An escaped quote in a value cannot introduce an initial BOM.
		$formatControl = '(?![\x{200C}\x{200D}\x{00AD}]|(?<=")(?<!\\\\")\x{FEFF})\p{Cf}';
		$pattern = '/' . $formatControl . '|[\p{Zl}\p{Zp}\x{7F}-\x{9F}]|' . self::UNSAFE_SELECTORS
			. '|(?<=\\\\[bfnrt])' . self::VARIATION . '|(?<=\\\\u(?:00[01][0-9a-f]|202[89]))' . self::VARIATION . '/u';
		return preg_replace_callback($pattern, static fn (array $match): string => $match[0] === "\x7F"
			? '\\u007f' : substr(json_encode($match[0], JSON_THROW_ON_ERROR), 1, -1), $json)
			?? throw new \JsonException('Could not escape invisible characters in JSON.');
	}

	/** Converts both Windows and standalone carriage-return line endings to LF. */
	public static function normalizeLines(string $text): string {
		return str_replace(["\r\n", "\r"], "\n", $text);
	}

	/** Locates the end of the visible label before spacing and controls at the end of a text segment. */
	public static function trimLabelEnd(string $text): string {
		// Skip an entire non-trailing run instead of retrying from each character within it.
		$pattern = '/(?:' . self::FORMAT_CONTROL . '|[\s\p{Z}\p{Cc}])++(?:\z|(*SKIP)(*FAIL))/u';
		return preg_replace($pattern, '', $text) ?? $text;
	}

	/** @return array<string,string> Optional readable companion to the exact path. */
	public static function displayPath(string $path): array {
		return self::companion($path, 'displayPath');
	}

	/** @return array<string,string> Readable companion to an exact reusable value, only when the two differ. */
	public static function companion(string $value, string $field): array {
		$display = self::markControls($value);
		return $display === $value ? [] : [$field => $display];
	}

	/**
	 * @param array<string,mixed> $row output row assembled by its module
	 * @param list<string> $labels explicitly selected display fields
	 * @param list<string> $bodies explicitly selected multiline fields
	 * @return array<string,mixed> row with the selected strings marked
	 */
	public static function fields(array $row, array $labels, array $bodies = []): array {
		foreach ($labels as $field) {
			if (is_string($row[$field] ?? null)) {
				$row[$field] = self::markControls($row[$field]);
			}
		}
		foreach ($bodies as $field) {
			if (is_string($row[$field] ?? null)) {
				$row[$field] = self::markControls($row[$field], multiline: true);
			}
		}
		return $row;
	}
}
