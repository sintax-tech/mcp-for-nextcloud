<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

/**
 * The body of a message as plain text the model can read, bounded.
 *
 * The plain-text part is used when the message has one. Otherwise the HTML part, already sanitized by the Mail app,
 * is turned into text here: style, script and head contents are dropped, block elements become line breaks, every tag
 * is removed and entities are decoded. Nothing is rendered and no remote resource is ever fetched. Control and
 * bidirectional formatting characters already stripped by Mail stay removed. Remaining invisible controls are marked.
 */
final class MailBodyText {
	/** Longest body returned, in characters: the same limit files_read applies to the text of a file. */
	public const MAX_CHARS = 100_000;

	/**
	 * The body text and whether it was cut.
	 *
	 * @param string $plain text/plain body of the message, possibly empty
	 * @param string|null $html sanitized HTML body, or null when there is none or the plain body is used
	 * @param int $maxChars most characters returned, at most MAX_CHARS
	 * @return array{text:string, format:string, truncated:bool, totalChars:int} the text, plain or html, the cut and
	 *     the length before the cut
	 */
	public static function from(string $plain, ?string $html, int $maxChars = self::MAX_CHARS): array {
		[$text, $format] = self::visiblePart($plain, $html);
		return self::markedBody(self::limit(self::clean($text), $format, $maxChars));
	}

	/**
	 * @param string $plain text/plain part, possibly empty
	 * @param string|null $html sanitized HTML part, when used
	 * @param int $maxChars maximum characters for each presentation
	 * @return array{array{text:string, format:string, truncated:bool, totalChars:int}, array{text:string,truncated:bool}}
	 *     the original body and its card display, converted from the same MIME part
	 */
	public static function withCard(string $plain, ?string $html, int $maxChars): array {
		[$text, $format] = self::visiblePart($plain, $html);
		$normalized = self::normalizeLines($text);
		$clean = self::cleanNormalized($normalized);
		// Bound the source before collapsing controls so they cannot make more of a truncated message readable.
		$model = self::markedBody(self::limit($clean, $format, $maxChars));
		$card = $clean === $normalized ? $model : self::markedBody(self::limit($normalized, $format, $maxChars));
		return [
			$model,
			['text' => $card['text'], 'truncated' => $card['truncated']],
		];
	}

	/** @param array{text:string,format:string,truncated:bool,totalChars:int} $body bounded body and metadata */
	public static function markedBody(array $body): array {
		$body['text'] = VisibleText::markControls($body['text'], multiline: true);
		return $body;
	}

	/**
	 * @param string $plain text/plain part, possibly empty
	 * @param string|null $html sanitized HTML part, when used
	 * @return array{string, 'plain'|'html'} selected part converted to plain text, before control cleanup
	 */
	private static function visiblePart(string $plain, ?string $html): array {
		if (trim($plain) === '' && $html !== null && trim($html) !== '') {
			return [self::htmlToText($html), 'html'];
		}
		return [$plain, 'plain'];
	}

	/**
	 * @param string $text cleaned body
	 * @param string $format selected MIME part
	 * @param int $maxChars most characters requested
	 * @return array{text:string,format:string,truncated:bool,totalChars:int} bounded body and truncation metadata
	 */
	public static function limit(string $text, string $format, int $maxChars): array {
		$total = mb_strlen($text);
		$limit = max(1, min($maxChars, self::MAX_CHARS));
		return [
			'text' => $total > $limit ? mb_substr($text, 0, $limit) : $text,
			'format' => $format,
			'truncated' => $total > $limit,
			'totalChars' => $total,
		];
	}

	/**
	 * HTML turned into text, without rendering it.
	 *
	 * @param string $html sanitized HTML
	 * @return string the visible text
	 */
	public static function htmlToText(string $html): string {
		$text = self::replace('~<(script|style|head|title)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
		$text = self::replace('~<!--.*?-->~s', ' ', $text);
		$text = self::replace('~<(br|hr)\b[^>]*>~i', "\n", $text);
		$text = self::replace('~</?(p|div|li|ul|ol|tr|table|h[1-6]|blockquote|pre|section|article|header|footer)\b[^>]*>~i', "\n", $text);
		$text = self::replace('~</t[dh]\s*>~i', "\t", $text);
		$text = strip_tags($text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = self::replace('/[ \t\x{00A0}]+/u', ' ', $text);
		return trim(self::replace("/ *\n[ \n]*/", "\n\n", $text));
	}

	/**
	 * preg_replace() that keeps the subject when PCRE gives up (backtrack or recursion limit, invalid UTF-8), so a
	 * hostile body can never turn into an empty one; strip_tags() still removes every tag afterwards.
	 *
	 * @param string $pattern regular expression
	 * @param string $replacement replacement
	 * @param string $subject text
	 * @return string the replaced text, or the subject unchanged
	 */
	private static function replace(string $pattern, string $replacement, string $subject): string {
		$result = preg_replace($pattern, $replacement, $subject);
		return $result ?? $subject;
	}

	/**
	 * Untrusted text made safe to show, keeping its line breaks and tabs.
	 *
	 * @param string $text raw text
	 * @return string the cleaned text
	 */
	public static function clean(string $text): string {
		return self::cleanNormalized(self::normalizeLines($text));
	}

	/** Removes the controls that the original Mail body projection already removed. */
	public static function cleanNormalized(string $text): string {
		return (string)preg_replace('/[^\P{Cc}\n\t]|[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
	}

	/**
	 * @param string $text source plain text in either presentation
	 * @return string valid UTF-8 with Unix line endings
	 */
	public static function normalizeLines(string $text): string {
		return VisibleText::normalizeLines(mb_scrub($text, 'UTF-8'));
	}
}
