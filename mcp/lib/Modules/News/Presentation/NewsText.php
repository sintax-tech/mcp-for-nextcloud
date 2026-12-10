<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Presentation;

/**
 * Neutralizes untrusted feed metadata and converts feed HTML bodies into inert plain text.
 *
 * Bidirectional formatting controls (U+061C, U+200E–U+200F, U+202A–U+202E, U+2066–U+2069), C0/C1 control
 * characters (except tab and line feed in body text), and unsafe URL schemes are removed or rejected.
 */
final class NewsText {
	/** Maximum plain-text body characters returned by news_read_item. */
	public const MAX_CHARS = 100_000;
	/** Maximum single-line label length for folder names, feed titles, article titles, and authors. */
	public const MAX_LABEL_CHARS = 1024;
	/** Hard cap on source HTML bytes inspected by the text parser. */
	public const MAX_HTML_BYTES = 524_288;
	/** Allow a useful prefix even for a short preview with substantial markup. */
	private const MIN_HTML_BYTES = 65_536;

	/** Bidi controls and marks, C0 except tab and line feed, DEL, C1. */
	private const REMOVED = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{0}-\x{8}\x{B}\x{E}-\x{1F}\x{7F}-\x{9F}]+/u';

	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * Scrubs invalid UTF-8, normalizes line endings, and removes bidi/control characters while keeping tabs and newlines.
	 *
	 * @param string $text Raw untrusted text.
	 * @return string Neutralized UTF-8 text.
	 */
	public static function clean(string $text): string {
		$text = mb_scrub($text, 'UTF-8');
		$text = str_replace(["\r\n", "\r", "\x0C"], "\n", $text);
		return preg_replace(self::REMOVED, '', $text) ?? '';
	}

	/**
	 * Normalizes single-line untrusted metadata such as a feed title, folder name, article title, or author.
	 *
	 * @param string|null $text Raw metadata string, or null.
	 * @return string|null Neutralized, single-line, bounded string, or null when input is null.
	 */
	public static function label(?string $text): ?string {
		if ($text === null) {
			return null;
		}
		$cleaned = self::clean($text);
		$singleLine = trim((string)(preg_replace('/[\r\n\t]+/', ' ', $cleaned) ?? $cleaned));
		return mb_substr($singleLine, 0, self::MAX_LABEL_CHARS, 'UTF-8');
	}

	/**
	 * Converts an untrusted HTML article body to bounded, neutralized plain text.
	 *
	 * @param string|null $html Raw HTML body stored by News, or null.
	 * @param int $maxChars Requested maximum character length (clamped to 1..MAX_CHARS).
	 * @return array{text:string, truncated:bool, totalChars:?int} Preview and full text length, when known.
	 */
	public static function body(?string $html, int $maxChars = self::MAX_CHARS): array {
		$limit = max(1, min($maxChars, self::MAX_CHARS));
		$byteLimit = min(self::MAX_HTML_BYTES, max(self::MIN_HTML_BYTES, $limit * 8));
		$sourceClipped = $html !== null && strlen($html) > $byteLimit;
		$prefix = $sourceClipped ? substr($html, 0, $byteLimit) : ($html ?? '');
		$text = $prefix === '' ? '' : self::clean(NewsHtml::text(mb_scrub($prefix, 'UTF-8')));
		$total = mb_strlen($text, 'UTF-8');
		return [
			'text' => $total > $limit ? mb_substr($text, 0, $limit, 'UTF-8') : $text,
			'truncated' => $sourceClipped || $total > $limit,
			'totalChars' => $sourceClipped ? null : $total,
		];
	}

	/**
	 * Validates and neutralizes an external URL, accepting only http and https links with a non-empty host.
	 *
	 * @param string|null $url Raw URL from a feed or item.
	 * @return string|null Safe neutralized HTTP(S) URL, or null when missing or unsafe.
	 */
	public static function safeUrl(?string $url): ?string {
		if ($url === null) {
			return null;
		}
		$cleaned = trim(self::clean($url));
		if ($cleaned === '' || preg_match('/[\s]/u', $cleaned) === 1) {
			return null;
		}
		$parts = parse_url($cleaned);
		if (!is_array($parts)) {
			return null;
		}
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = (string)($parts['host'] ?? '');
		if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
			return null;
		}
		return $cleaned;
	}

	/**
	 * Formats a Unix timestamp stored by News as UTC ISO-8601.
	 *
	 * @param int|null $timestamp Publication Unix timestamp, or null/non-positive when absent.
	 * @return string|null UTC timestamp string (`Y-m-d\TH:i:s\Z`), or null.
	 */
	public static function isoDate(?int $timestamp): ?string {
		if ($timestamp === null || $timestamp <= 0) {
			return null;
		}
		return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
	}
}
