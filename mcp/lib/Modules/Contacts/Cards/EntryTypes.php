<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Document;
use Sabre\VObject\Property;

/**
 * The TYPE parameter and the preferred mark of one e-mail, phone or address.
 *
 * vCard 3.0 marks the preferred entry with TYPE=PREF, vCard 4.0 with the PREF parameter. TYPE=PREF is never written alone:
 * the Nextcloud Contacts app hid entries that had no other type (nextcloud/contacts#1847).
 */
final class EntryTypes {
	/** The type value that means "preferred" in vCard 3.0. */
	private const PREFERRED = 'pref';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param Property $entry e-mail, phone or address of a card
	 * @return array{types:list<string>, preferred:bool} lower-case types without the preferred mark, and that mark
	 */
	public static function read(Property $entry): array {
		$types = array_keys(self::spellings($entry));
		return [
			'types' => array_values(array_map(static fn (int|string $type): string => VisibleText::markControls((string)$type),
				array_filter($types, static fn (int|string $type): bool => $type !== self::PREFERRED))),
			'preferred' => isset($entry['PREF']) || in_array(self::PREFERRED, $types, true),
		];
	}

	/**
	 * Replaces the types and the preferred mark, leaving the parameters alone when nothing changes.
	 *
	 * @param Property $entry entry of the card being edited
	 * @param list<string> $types requested types
	 * @param bool|null $preferred requested mark, or null to keep the current one
	 * @param string $field argument path named by a refusal
	 * @return void
	 * @throws ArgumentValidationException when a type is malformed or the preferred mark would stand alone
	 */
	public static function write(Property $entry, array $types, ?bool $preferred, string $field): void {
		$wanted = self::requested($types, $field . '.types');
		if ($preferred === true && $wanted === []) {
			throw new ArgumentValidationException('Invalid argument: ' . $field . '.preferred', $field . '.preferred',
				Translator::t('a preferred entry needs at least one type, such as home or work'));
		}
		$current = self::read($entry);
		$mark = $wanted !== [] && ($preferred ?? $current['preferred']);
		$spellings = self::spellings($entry);
		$before = array_values(array_diff(array_map(strval(...), array_keys($spellings)), [self::PREFERRED]));
		// PREF=2 is a lower preference; asking for the preferred entry always makes it the first one.
		$lower = $preferred === true && isset($entry['PREF']) && (string)$entry['PREF'] !== '1';
		if (!$lower && $mark === $current['preferred'] && self::same($before, $wanted)) {
			return;
		}
		$values = array_map(static fn (string $type): string => $spellings[$type] ?? strtoupper($type), $wanted);
		$modern = $entry->parent instanceof Document && $entry->parent->getDocumentType() === Document::VCARD40;
		if ($mark && $modern) {
			$entry['PREF'] = $preferred === true || !isset($entry['PREF']) ? '1' : (string)$entry['PREF'];
		} else {
			unset($entry['PREF']);
			if ($mark) {
				$values[] = 'PREF';
			}
		}
		unset($entry['TYPE']);
		if ($values !== []) {
			$entry['TYPE'] = $values;
		}
	}

	/**
	 * @param list<string> $types requested types
	 * @param string $field argument path named by a refusal
	 * @return list<string> lower-case types, each once
	 * @throws ArgumentValidationException when a type cannot be a parameter value or is the preferred mark
	 */
	private static function requested(array $types, string $field): array {
		$wanted = [];
		foreach ($types as $type) {
			$type = mb_strtolower(trim($type));
			if ($type === self::PREFERRED) {
				throw new ArgumentValidationException('Invalid argument: ' . $field, $field,
					Translator::t('use preferred: true instead of the type pref'));
			}
			if (preg_match('/^[^\p{C},;:"]{1,64}$/u', $type) !== 1) {
				throw new ArgumentValidationException('Invalid argument: ' . $field, $field,
					Translator::t('a type is one word, such as home, work or cell; use label for a custom name'));
			}
			$wanted[$type] = $type;
		}
		return array_values($wanted);
	}

	/**
	 * @param Property $entry entry of a card
	 * @return array<int|string, string> stored spelling of every type by its lower-case form
	 */
	private static function spellings(Property $entry): array {
		$spellings = [];
		foreach (isset($entry['TYPE']) ? $entry['TYPE']->getParts() : [] as $part) {
			// A quoted list ("home,work") reaches here as one value.
			foreach (explode(',', (string)$part) as $type) {
				$type = trim($type);
				if ($type !== '') {
					$spellings[mb_strtolower($type)] ??= $type;
				}
			}
		}
		return $spellings;
	}

	/**
	 * @param list<string> $before types of the card
	 * @param list<string> $after requested types
	 * @return bool whether both hold the same types, in any order
	 */
	private static function same(array $before, array $after): bool {
		sort($before);
		sort($after);
		return $before === $after;
	}
}
