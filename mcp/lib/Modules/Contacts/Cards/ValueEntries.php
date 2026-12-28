<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component\VCard;

/** The e-mails or the phones of a card, each a plain value or a value with its types, preferred mark and label. */
final class ValueEntries {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card parsed contact card
	 * @param string $name EMAIL or TEL
	 * @return list<array{value:string, types:list<string>, preferred:bool, label:string}> display values, in card order
	 */
	public static function read(VCard $card, string $name): array {
		$entries = [];
		foreach ($card->select($name) as $entry) {
			$entries[] = ['value' => VisibleText::markControls((string)$entry)] + EntryTypes::read($entry)
				+ ['label' => VisibleText::markControls(EntryLabel::read($card, $entry))];
		}
		return $entries;
	}

	/**
	 * Replaces the values in order. A plain string changes only the value; an object also states the types.
	 *
	 * @param VCard $card card being edited
	 * @param string $name EMAIL or TEL
	 * @param list<string|array{value:string, types:list<string>, preferred?:bool, label?:string}> $values validated argument
	 * @param string $field argument name, for a refusal
	 * @return void
	 * @throws \OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException when the types of an entry cannot be written
	 */
	public static function write(VCard $card, string $name, array $values, string $field): void {
		foreach (EntryList::resize($card, $name, count($values)) as $index => $entry) {
			$value = $values[$index];
			$entry->setValue(is_array($value) ? $value['value'] : $value);
			if (is_array($value)) {
				EntryList::describe($card, $entry, $value, $field . '[' . $index . ']');
			}
		}
	}
}
