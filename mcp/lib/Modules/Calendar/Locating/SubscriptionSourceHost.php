<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use OCA\Mcp\Platform\Text\VisibleText;

/**
 * Reduces a subscription feed URL to its scheme and host (#93). Many providers put the credential in the URL itself,
 * so its path, query, fragment, user information and port never leave the native store.
 */
final class SubscriptionSourceHost {
	/** @var list<string> feed schemes whose host may be published; the Calendar app often stores webcal:// */
	private const SCHEMES = ['http', 'https', 'webcal', 'webcals'];

	/**
	 * Scheme, optional user information, host (a bracketed IPv6 literal or a run without delimiters) and an optional
	 * numeric port, followed by the end of the source or the start of its path, query or fragment.
	 */
	private const AUTHORITY = '~\A(?<scheme>[A-Za-z][A-Za-z0-9+.\-]*)://(?:[^/?#@]*@)?(?<host>\[[0-9A-Fa-f:.]+\]|[^/?#@:\[\]]+)(?::[0-9]*)?(?=[/?#]|\z)~';

	/**
	 * A host name: dot-separated labels of ASCII letters, digits, hyphen and underscore, well-formed percent escapes or
	 * non-ASCII characters that are neither controls nor separators. Invisible format characters are left for
	 * VisibleText to mark.
	 */
	private const NAME = '~\A(?:[a-z0-9_\-]|%[0-9a-f]{2}|[^\x00-\x7F\p{Cc}\p{Z}])+(?:\.(?:[a-z0-9_\-]|%[0-9a-f]{2}|[^\x00-\x7F\p{Cc}\p{Z}])+)*\z~u';

	/** Longest host name DNS allows; anything longer is not a usable feed address. */
	private const MAX_HOST = 253;

	/** Longest label DNS allows. */
	private const MAX_LABEL = 63;

	/** Not instantiable: a pure reduction of one value. */
	private function __construct() {}

	/**
	 * @param string|null $source native subscription source URL
	 * @return string|null lower-case "scheme://host" with the stored scheme and invisible characters marked, or null
	 *                     for a missing or invalid source, or one that is not HTTP(S) or webcal(s)
	 */
	public static function of(?string $source): ?string {
		// Split on ASCII delimiters only: parse_url() rewrites non-ASCII bytes it deems control characters, which
		// would corrupt the UTF-8 that VisibleText must see to mark invisible characters.
		if ($source === null || preg_match(self::AUTHORITY, $source, $match) !== 1) {
			return null;
		}
		$scheme = strtolower($match['scheme']);
		$host = strtolower($match['host']);
		if (!in_array($scheme, self::SCHEMES, true) || strlen($host) > self::MAX_HOST || !self::validHost($host)) {
			return null;
		}
		return $scheme . '://' . VisibleText::markControls($host);
	}

	/**
	 * @param string $host lower-case host as delimited in the source
	 * @return bool whether it is a bracketed IPv6 literal, an IPv4 address or a well-formed host name
	 */
	private static function validHost(string $host): bool {
		if (str_starts_with($host, '[')) {
			return str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		if (preg_match('~\A[0-9.]+\z~', $host) === 1) {
			return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
		}
		if (!mb_check_encoding($host, 'UTF-8') || preg_match(self::NAME, $host) !== 1) {
			return false;
		}
		foreach (explode('.', $host) as $label) {
			if (strlen($label) > self::MAX_LABEL) {
				return false;
			}
		}
		return true;
	}
}
