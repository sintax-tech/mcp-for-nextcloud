<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property;

/** The custom name of one entry: the X-ABLabel that shares its itemN group, as Apple and Nextcloud Contacts store it. */
final class EntryLabel {
	/** Property that names the entry of its group. */
	private const LABEL = 'X-ABLABEL';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card card that holds the entry
	 * @param Property $entry e-mail, phone or address
	 * @return string the label without Apple's `_$!<Home>!$_` wrapper, or '' when the entry has none
	 */
	public static function read(VCard $card, Property $entry): string {
		$label = self::find($card, $entry);
		$text = $label === null ? '' : (string)$label;
		return preg_match('/^_\$!<(.*)>!\$_$/su', $text, $match) === 1 ? $match[1] : $text;
	}

	/**
	 * Sets, replaces or clears the label. An entry that shares its group with another one moves to a group of its own first.
	 *
	 * @param VCard $card card being edited
	 * @param Property $entry entry of that card
	 * @param string $text label, or '' to clear it
	 * @return void
	 */
	public static function write(VCard $card, Property $entry, string $text): void {
		if ($text === self::read($card, $entry)) {
			return;
		}
		if ($entry->group === null || $entry->group === '' || self::shared($card, $entry)) {
			$entry->group = $text === '' ? null : self::freeGroup($card);
		}
		$label = self::find($card, $entry);
		if ($text === '') {
			if ($label !== null) {
				$card->remove($label);
			}
		} elseif ($label !== null) {
			$label->setValue($text);
		} else {
			$card->add($card->createProperty($entry->group . '.X-ABLabel', $text));
		}
	}

	/**
	 * Removes an entry together with the label that only named it.
	 *
	 * @param VCard $card card being edited
	 * @param Property $entry entry of that card
	 * @return void
	 */
	public static function remove(VCard $card, Property $entry): void {
		$label = self::shared($card, $entry) ? null : self::find($card, $entry);
		if ($label !== null) {
			$card->remove($label);
		}
		$card->remove($entry);
	}

	/**
	 * @param VCard $card card that holds the entry
	 * @param Property $entry entry of that card
	 * @return Property|null the label property of its group
	 */
	private static function find(VCard $card, Property $entry): ?Property {
		foreach (self::group($card, $entry) as $property) {
			if (strtoupper((string)$property->name) === self::LABEL) {
				return $property;
			}
		}
		return null;
	}

	/**
	 * @param VCard $card card that holds the entry
	 * @param Property $entry entry of that card
	 * @return bool whether the group names another standard property too
	 */
	private static function shared(VCard $card, Property $entry): bool {
		foreach (self::group($card, $entry) as $property) {
			if (!str_starts_with(strtoupper((string)$property->name), 'X-')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param VCard $card card that holds the entry
	 * @param Property $entry entry of that card
	 * @return list<Property> the other properties of its group, or none when it has no group
	 */
	private static function group(VCard $card, Property $entry): array {
		if ($entry->group === null || $entry->group === '') {
			return [];
		}
		return array_values(array_filter($card->children(), static fn (mixed $property): bool => $property instanceof Property
			&& $property !== $entry && strcasecmp((string)$property->group, (string)$entry->group) === 0));
	}

	/**
	 * @param VCard $card card being edited
	 * @return string an itemN group no property uses
	 */
	private static function freeGroup(VCard $card): string {
		$last = 0;
		foreach ($card->children() as $property) {
			if ($property instanceof Property && preg_match('/^item(\d{1,9})$/i', (string)$property->group, $match) === 1) {
				$last = max($last, (int)$match[1]);
			}
		}
		return 'item' . ($last + 1);
	}
}
