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
	 * Sets, replaces or clears the label inside the group of the entry, which keeps every other property it ties together.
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
		if ($entry->group === null || $entry->group === '') {
			$entry->group = self::freeGroup($card);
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
	 * Removes an entry, and its label when nothing else is left in the group. Every other property of the group stays, even
	 * alone: an unknown extension is data somebody stored.
	 *
	 * @param VCard $card card being edited
	 * @param Property $entry entry of that card
	 * @return void
	 */
	public static function remove(VCard $card, Property $entry): void {
		$rest = self::group($card, $entry);
		$card->remove($entry);
		if (array_filter($rest, static fn (Property $property): bool => strtoupper((string)$property->name) !== self::LABEL) === []) {
			array_walk($rest, static fn (Property $label) => $card->remove($label));
		}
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
