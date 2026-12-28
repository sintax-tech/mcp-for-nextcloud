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
use Sabre\VObject\Component\VCard;

/** The postal addresses of a card: the ADR components, types, preferred mark and label of each one. */
final class AddressEntries {
	/** @var array<string, int> position of every address part in the ADR value */
	public const PARTS = ['street' => 2, 'extended' => 1, 'postcode' => 5, 'city' => 3, 'region' => 4, 'country' => 6, 'pobox' => 0];

	/** Number of components of an ADR value. */
	private const SIZE = 7;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card parsed contact card
	 * @return list<array<string, mixed>> types, preferred, label and every address part, as display values in card order
	 */
	public static function read(VCard $card): array {
		$entries = [];
		foreach ($card->select('ADR') as $entry) {
			$parts = $entry->getParts();
			$address = EntryTypes::read($entry) + ['label' => VisibleText::markControls(EntryLabel::read($card, $entry))];
			foreach (self::PARTS as $part => $position) {
				$address[$part] = VisibleText::markControls(ComponentLists::text($parts[$position] ?? ''), multiline: true);
			}
			$entries[] = $address;
		}
		return $entries;
	}

	/**
	 * Replaces the addresses in order. The extended address the call does not name stays as it is in the card.
	 *
	 * @param VCard $card card being edited
	 * @param list<array<string, mixed>> $addresses validated argument
	 * @return void
	 * @throws ArgumentValidationException when an address is empty or its types cannot be written
	 */
	public static function write(VCard $card, array $addresses): void {
		foreach (EntryList::resize($card, 'ADR', count($addresses)) as $index => $entry) {
			$field = 'addresses[' . $index . ']';
			$current = array_pad($entry->getParts(), self::SIZE, '');
			$parts = $current;
			foreach (self::PARTS as $part => $position) {
				if (array_key_exists($part, $addresses[$index])) {
					$parts[$position] = ComponentLists::replaced($current[$position], $addresses[$index][$part]);
				}
			}
			if (trim(implode('', array_map(ComponentLists::text(...), $parts))) === '') {
				throw new ArgumentValidationException('Invalid argument: ' . $field, $field,
					Translator::t('fill in at least one part of the address'));
			}
			if ($parts !== $current) {
				$entry->setParts($parts);
			}
			EntryList::describe($card, $entry, $addresses[$index], $field);
		}
	}
}
