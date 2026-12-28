<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Parser\MimeDir;
use Sabre\VObject\Property;

/**
 * Keeps the components of N and ADR that hold several values, such as `N:Dias,Silva;Ana;;;`.
 *
 * The parser unescapes a component before it could split it, so the comma between two values and an escaped comma look
 * the same afterwards, and writing the card back would escape both. This reads the stored line again and puts a list
 * where the component had one; the serializer writes a list with plain commas. The serializer of vCard 2.1 cannot write a
 * list, so a card in an old format ({@see LegacyFormat}) stays as the parser read it.
 */
final class ComponentLists {
	/** Properties whose components may hold a list of values. */
	private const PROPERTIES = ['N', 'ADR'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card card just parsed, changed in place
	 * @param string $data text it was parsed from
	 * @return void
	 */
	public static function restore(VCard $card, string $data): void {
		if (LegacyFormat::in($card)) {
			return;
		}
		$text = preg_replace('/(?:\r\n|\n|\r)[ \t]/', '', $data) ?? '';
		foreach (self::PROPERTIES as $name) {
			// The parser keeps the properties of one name in the order of their lines.
			$properties = array_values($card->select($name));
			$found = preg_match_all('/^(?:[^.;:\r\n]+\.)?' . $name . '((?:;(?:[^";:\r\n]|"[^"\r\n]*")*+)*+):([^\r\n]*)/mi', $text, $lines);
			if ($found !== count($properties)) {
				continue;
			}
			foreach ($properties as $index => $property) {
				$components = self::stored($property, $lines[2][$index]);
				if ($components !== null) {
					$property->setParts($components);
				}
			}
		}
	}

	/**
	 * @param mixed $component component of N or ADR, one text or a list of texts
	 * @return string the component as one text, its values joined by commas
	 */
	public static function text(mixed $component): string {
		return is_array($component) ? implode(',', array_map(strval(...), $component)) : (string)$component;
	}

	/**
	 * @param mixed $current stored component
	 * @param string $sent text of the call
	 * @return mixed the stored component when the text says the same, so a list stays a list; the text otherwise
	 */
	public static function replaced(mixed $current, string $sent): mixed {
		return $sent === self::text($current) ? $current : $sent;
	}

	/**
	 * @param Property $property N or ADR of a parsed card
	 * @param string $raw its value as stored, still escaped
	 * @return list<string|list<string>>|null its components, or null when none holds a list or the value cannot be split safely
	 */
	private static function stored(Property $property, string $raw): ?array {
		$components = [];
		$lists = false;
		foreach (self::split($raw, ';') as $component) {
			$values = array_map(static fn (string $value): string => MimeDir::unescapeValue($value, ''), self::split($component, ','));
			$lists = $lists || count($values) > 1;
			$components[] = count($values) > 1 ? $values : $values[0];
		}
		// Only what the parser read may be replaced; a line it understood in another way stays as it parsed it.
		return $lists && array_map(self::text(...), $components) === array_map(strval(...), $property->getParts()) ? $components : null;
	}

	/**
	 * @param string $raw escaped text
	 * @param string $separator one character
	 * @return list<string> the pieces between separators that are not escaped, still escaped
	 */
	private static function split(string $raw, string $separator): array {
		$pieces = [''];
		foreach (preg_split('/(\\\\.|' . $separator . ')/s', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $token) {
			if ($token === $separator) {
				$pieces[] = '';
			} else {
				$pieces[array_key_last($pieces)] .= $token;
			}
		}
		return $pieces;
	}
}
