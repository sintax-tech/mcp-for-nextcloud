<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

/**
 * The lines of a card in a form two copies can be compared by, read from the stored text and never from the parser.
 *
 * Only what no reader can tell apart is dropped: folding, the order of properties and parameters, and the case of
 * their names. PRODID and REV are left out, because a server may stamp them on the card it stores.
 */
final class CardLines {
	/** Properties a server may stamp on the card it stores. */
	private const REWRITTEN = ['PRODID', 'REV'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $vcard serialized card
	 * @return list<string> its lines without folding, names in capitals and everything in one order
	 */
	public static function of(string $vcard): array {
		$lines = [];
		foreach (preg_split('/\r\n|\n|\r/', preg_replace('/(?:\r\n|\n|\r)[ \t]/', '', $vcard) ?? $vcard) ?: [] as $line) {
			if (preg_match('/^([^;:]+)((?:;(?:[^";:]|"[^"]*")*+)*+):(.*)$/s', $line, $parts) !== 1) {
				$lines[] = $line;
				continue;
			}
			$name = strtoupper($parts[1]);
			if (!in_array($name, self::REWRITTEN, true)) {
				$lines[] = $name . self::parameters($parts[2]) . ':' . $parts[3];
			}
		}
		sort($lines);
		return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
	}

	/**
	 * Names the properties two cards do not share, whatever field shows them.
	 *
	 * @param string $before serialized card
	 * @param string $after serialized card that replaces it
	 * @return array{added:list<string>, changed:list<string>, removed:list<string>} property names without their group
	 */
	public static function difference(string $before, string $after): array {
		$old = self::byProperty($before);
		$new = self::byProperty($after);
		$shared = array_keys(array_intersect_key($old, $new));
		return [
			'added' => array_map(strval(...), array_keys(array_diff_key($new, $old))),
			'changed' => array_values(array_map(strval(...), array_filter($shared, static fn (int|string $name): bool => $old[$name] !== $new[$name]))),
			'removed' => array_map(strval(...), array_keys(array_diff_key($old, $new))),
		];
	}

	/**
	 * @param string $vcard serialized card
	 * @return array<string, list<string>> its lines by property name
	 */
	private static function byProperty(string $vcard): array {
		$properties = [];
		foreach (self::of($vcard) as $line) {
			$name = substr($line, 0, strcspn($line, ';:'));
			$dot = strrpos($name, '.');
			$properties[$dot === false ? $name : substr($name, $dot + 1)][] = $line;
		}
		ksort($properties);
		return $properties;
	}

	/**
	 * @param string $raw parameters of a line, each after its semicolon
	 * @return string the same parameters, names in capitals and in one order
	 */
	private static function parameters(string $raw): string {
		preg_match_all('/;((?:[^";]|"[^"]*")*+)/', $raw, $found);
		$parameters = array_map(static function (string $parameter): string {
			$pair = explode('=', $parameter, 2);
			return strtoupper($pair[0]) . (isset($pair[1]) ? '=' . $pair[1] : '');
		}, $found[1]);
		sort($parameters);
		return implode('', array_map(static fn (string $parameter): string => ';' . $parameter, $parameters));
	}
}
