<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Document;

/** The parts of the name (vCard N), independent of the display name (FN). */
final class StructuredName {
	/** @var list<string> the parts, in the order of the N value */
	public const PARTS = ['family', 'given', 'additional', 'prefix', 'suffix'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $card parsed contact card
	 * @return array<string, string> every part as a display value, '' when the card lacks it
	 */
	public static function read(VCard $card): array {
		$stored = isset($card->N) ? $card->N->getParts() : [];
		$name = [];
		foreach (self::PARTS as $position => $part) {
			$name[$part] = VisibleText::markControls(ComponentLists::text($stored[$position] ?? ''));
		}
		return $name;
	}

	/**
	 * Changes the parts sent and keeps the others. An empty value, or parts that end up all empty, clears the name.
	 *
	 * @param VCard $card card being edited
	 * @param array<string, string> $name validated argument
	 * @return void
	 */
	public static function write(VCard $card, array $name): void {
		$current = array_pad(isset($card->N) ? $card->N->getParts() : [], count(self::PARTS), '');
		$parts = $current;
		foreach (self::PARTS as $position => $part) {
			$parts[$position] = $name === [] ? '' : (isset($name[$part]) ? ComponentLists::replaced($current[$position], $name[$part]) : $current[$position]);
		}
		if (trim(implode('', array_map(ComponentLists::text(...), $parts))) === '') {
			self::clear($card);
		} elseif (!isset($card->N)) {
			$card->add('N', $parts);
		} elseif ($parts !== $current) {
			$card->N->setParts($parts);
		}
	}

	/**
	 * Empties the name. N is mandatory before vCard 4.0, so there it stays with every component empty.
	 *
	 * @param VCard $card card being edited
	 * @return void
	 */
	private static function clear(VCard $card): void {
		if ($card->getDocumentType() === Document::VCARD40) {
			$card->remove('N');
		} elseif (isset($card->N)) {
			$card->N->setParts(array_fill(0, count(self::PARTS), ''));
		}
	}
}
