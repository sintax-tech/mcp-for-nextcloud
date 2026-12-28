<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

/**
 * Says whether the card stored in the destination is the original, before the original is removed.
 *
 * Both texts are compared line by line as they are stored. Parsing them first would hide a difference: the parser reads
 * `Dias,Silva` (two family names) and `Dias\,Silva` (one) as the same text. Only what no reader can tell apart is
 * ignored: folding, the order of properties and parameters, and the case of their names. Any other difference, even a
 * harmless one, counts as a different card, because the answer decides a deletion.
 */
final class CopiedCard {
	/** Properties a server may stamp on the card it stores. */
	private const REWRITTEN = ['PRODID', 'REV'];

	/**
	 * @param string $original vCard read from the source
	 * @param string $stored vCard read back from the destination
	 * @return bool whether both hold exactly the same properties, parameters and values
	 */
	public function matches(string $original, string $stored): bool {
		return $original === $stored || self::lines($original) === self::lines($stored);
	}

	/**
	 * @param string $vcard serialized card
	 * @return list<string> its lines without folding, names in capitals and everything in one order
	 */
	private static function lines(string $vcard): array {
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
