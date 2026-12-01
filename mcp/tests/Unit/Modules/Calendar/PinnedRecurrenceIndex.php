<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

/** Executes only the verbatim, SHA-checked read-only index method; no backend constructor, SQL or write methods. */
final class PinnedRecurrenceIndex {
	/** Static test fixture only. */
	private function __construct() {}

	/** @param string $major Supported server pin. @return object Isolated native index reader over the development Sabre pinned to both servers. */
	public static function reader(string $major): object {
		$namespace = __NAMESPACE__ . '\\NativeIndex' . $major;
		$class = $namespace . '\\IndexProjection';
		if (!class_exists($class, false)) {
			$source = self::source($major, 'apps/dav/lib/CalDAV/CalDavBackend.php');
			preg_match_all('/^use [^;]+;/m', $source, $imports);
			if ($major === '35') {
				$reader = self::source($major, 'apps/dav/lib/CalDAV/EventReaderRRule.php');
				eval(str_replace('namespace OCA\\DAV\\CalDAV;', 'namespace ' . $namespace . ';', substr($reader, 5)));
			}
			$method = self::method($source, 'getDenormalizedData');
			eval('namespace ' . $namespace . ';' . implode("\n", $imports[0])
				. 'final class IndexProjection { public const MAX_DATE = "2038-01-01"; public const CLASSIFICATION_PUBLIC = 0;'
				. 'public const CLASSIFICATION_PRIVATE = 1; public const CLASSIFICATION_CONFIDENTIAL = 2; public ' . $method . '}');
		}
		return new $class();
	}

	/** @param string $major Supported server pin. @return object Only the native last-occurrence method, with its hash-checked MAX_DATE constant. */
	public static function imipReader(string $major): object {
		$namespace = __NAMESPACE__ . '\\NativeIndex' . $major;
		$class = $namespace . '\\ImipReader';
		if (!class_exists($class, false)) {
			$source = self::source($major, 'apps/dav/lib/CalDAV/Schedule/IMipService.php');
			$plugin = self::source($major, 'apps/dav/lib/CalDAV/Schedule/IMipPlugin.php');
			if (!str_contains($plugin, "public const MAX_DATE = '2038-01-01';")) { throw new \RuntimeException('Native IMip MAX_DATE changed'); }
			preg_match_all('/^use [^;]+;/m', $source, $imports);
			eval('namespace ' . $namespace . ';' . implode("\n", $imports[0])
				. 'final class IMipPlugin { public const MAX_DATE = "2038-01-01"; } final class ImipReader { public '
				. self::method($source, 'getLastOccurrence') . '}');
		}
		return new $class();
	}

	/** @param string $major Server major. @param string $relative Native source path. @return string Exactly the bytes verified and later evaluated. */
	private static function source(string $major, string $relative): string {
		$root = __DIR__ . '/../../../fixtures/calendar-recurrence-native';
		$pins = json_decode((string)file_get_contents($root . '/sources.json'), true, 512, JSON_THROW_ON_ERROR);
		$source = (string)file_get_contents($root . '/' . $major . '/' . $relative);
		if (hash('sha256', $source) !== $pins['server'][$major]['files'][$relative]['sha256']) {
			throw new \RuntimeException('Native index source hash mismatch');
		}
		return $source;
	}

	/** @param string $source Verified PHP source. @param string $name Method to extract. @return string Verbatim function token sequence, no other native method is evaluated. */
	private static function method(string $source, string $name): string {
		$tokens = token_get_all($source);
		foreach ($tokens as $i => $token) {
			if (!is_array($token) || $token[0] !== T_FUNCTION) { continue; }
			$j = $i + 1;
			while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { ++$j; }
			if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) { continue; }
			$out = ''; $depth = 0; $opened = false;
			foreach (array_slice($tokens, $i) as $part) {
				$out .= is_array($part) ? $part[1] : $part;
				if ($part === '{') { ++$depth; $opened = true; }
				if ($part === '}' && --$depth === 0 && $opened) { return $out; }
			}
		}
		throw new \RuntimeException('Native index method missing');
	}
}
