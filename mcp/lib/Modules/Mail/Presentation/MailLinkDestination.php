<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

/** Accepts only destinations that can be reported intact, as untrusted data. */
final class MailLinkDestination {
	/** Unsafe source characters in the URL as it would be shown to the reader. */
	private const UNSAFE = '~[\p{Cc}\p{Cf}\p{Z}\x{FFFD}<>"\x{27}\x{60}\\\\]~u';

	/** Static validation only. */
	private function __construct() {
	}

	/**
	 * @param string $url attribute value as parsed from the raw HTML
	 * @param int $maxBytes longest allowed destination in bytes
	 * @return bool whether the input URI can be returned without modification
	 */
	public static function accepts(string $url, int $maxBytes): bool {
		if (strlen($url) > $maxBytes || preg_match(self::UNSAFE, $url) !== 0
			|| html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $url) {
			return false;
		}
		$parts = parse_url($url);
		return match (strtolower($parts['scheme'] ?? '')) {
			'http', 'https' => isset($parts['host']) && $parts['host'] !== '',
			'mailto' => self::acceptsMailto($parts),
			default => false,
		};
	}

	/**
	 * Inspect each mailto field once, after splitting on the URI's own delimiters. Only the message body can be multiline.
	 *
	 * @param array<string, int|string> $parts result of parse_url() for a mailto URI
	 * @return bool whether all recipients and header fields are free of decoded controls
	 */
	private static function acceptsMailto(array $parts): bool {
		$recipient = (string)($parts['path'] ?? '');
		$query = (string)($parts['query'] ?? '');
		if (isset($parts['host']) || isset($parts['fragment']) || ($recipient === '' && $query === '')
			|| self::hasMailControls(rawurldecode($recipient))) {
			return false;
		}
		foreach (explode('&', $query) as $field) {
			[$name, $value] = explode('=', $field, 2) + [1 => ''];
			$name = rawurldecode($name);
			if (self::hasMailControls($name) || (strtolower($name) !== 'body' && self::hasMailControls(rawurldecode($value)))) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $value decoded address or header field
	 * @return bool whether the field contains a control or could not be checked as UTF-8
	 */
	private static function hasMailControls(string $value): bool {
		return preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) !== 0;
	}
}
