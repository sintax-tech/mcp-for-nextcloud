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
	 * @return array{text:string, truncated:bool, totalChars:int} Plain text, truncation flag, and full length.
	 */
	public static function body(?string $html, int $maxChars = self::MAX_CHARS): array {
		if ($html === null || trim($html) === '') {
			return ['text' => '', 'truncated' => false, 'totalChars' => 0];
		}
		$text = self::clean(self::htmlToText($html));
		$limit = max(1, min($maxChars, self::MAX_CHARS));
		$total = mb_strlen($text, 'UTF-8');
		return [
			'text' => $total > $limit ? mb_substr($text, 0, $limit, 'UTF-8') : $text,
			'truncated' => $total > $limit,
			'totalChars' => $total,
		];
	}

	/**
	 * Strips script/style/head blocks, converts block boundaries to newlines, removes tags, and decodes entities.
	 *
	 * @param string $html Raw HTML snippet.
	 * @return string Plain text before control-character neutralization.
	 */
	public static function htmlToText(string $html): string {
		$text = self::replace('~<(script|style|head|title)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
		$text = self::replace('~<!--.*?-->~s', ' ', $text);
		$text = self::replace('~<(br|hr)\b[^>]*>~i', "\n", $text);
		$text = self::replace('~</?(p|div|li|ul|ol|tr|table|h[1-6]|blockquote|pre|section|article|header|footer|dt|dd|figcaption|figure)\b[^>]*>~i', "\n", $text);
		$text = self::replace('~</t[dh]\s*>~i', "\t", $text);
		$text = strip_tags($text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = self::replace('/[ \t\x{00A0}]+/u', ' ', $text);
		$text = self::replace('/ *\n */', "\n", $text);
		return trim(self::replace("/\n{3,}/", "\n\n", $text));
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

	/**
	 * PCRE replacement that preserves the subject if PCRE fails on hostile input; strip_tags still runs afterwards.
	 *
	 * @param string $pattern Regular expression.
	 * @param string $replacement Replacement string.
	 * @param string $subject Input text.
	 * @return string Replaced text or original subject.
	 */
	private static function replace(string $pattern, string $replacement, string $subject): string {
		$result = preg_replace($pattern, $replacement, $subject);
		return $result ?? $subject;
	}
}
