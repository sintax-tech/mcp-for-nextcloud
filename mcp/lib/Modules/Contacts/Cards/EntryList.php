<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property;

/** The repeated entries of one property, replaced by position so the ones that stay keep their parameters and group. */
final class EntryList {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Leaves the card with exactly that many entries: the first ones as they are, new empty ones after them.
	 *
	 * @param VCard $card card being edited
	 * @param string $name vCard property name
	 * @param int $count number of entries wanted
	 * @return list<Property> the entries, in order
	 */
	public static function resize(VCard $card, string $name, int $count): array {
		$entries = array_values($card->select($name));
		foreach (array_slice($entries, $count) as $surplus) {
			EntryLabel::remove($card, $surplus);
		}
		$entries = array_slice($entries, 0, $count);
		while (count($entries) < $count) {
			$entries[] = $card->add($name, '');
		}
		return $entries;
	}

	/**
	 * Applies the types, the preferred mark and the label of an entry sent as an object.
	 *
	 * @param VCard $card card being edited
	 * @param Property $entry entry of that card
	 * @param array{types:list<string>, preferred?:bool, label?:string} $input validated entry; an omitted preferred or label is kept
	 * @param string $field argument path named by a refusal
	 * @return void
	 * @throws \OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException when the types cannot be written
	 */
	public static function describe(VCard $card, Property $entry, array $input, string $field): void {
		EntryTypes::write($entry, $input['types'], $input['preferred'] ?? null, $field);
		if (array_key_exists('label', $input)) {
			EntryLabel::write($card, $entry, $input['label']);
		}
	}
}
