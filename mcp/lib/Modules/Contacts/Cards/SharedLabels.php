<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Cards;

use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property;
use Sabre\VObject\Property\Binary;

/** Finds the entries whose label an edit changes without naming them, because they share the itemN group of an entry it names. */
final class SharedLabels {
	/** Properties of a group that describe its entries and are none themselves. */
	private const DESCRIPTIONS = ['X-ABLABEL', 'X-ABADR'];

	/** Detail that already shows the label of every entry of a property. */
	private const DETAILS = ['EMAIL' => 'email_details', 'TEL' => 'phone_details', 'ADR' => 'addresses'];

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param VCard $before card as stored
	 * @param VCard $after card as the edit leaves it
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return list<array{property:string, value:string, before:string, after:string}> display values of every entry whose
	 *     label changes and that the plan does not show already
	 */
	public static function changed(VCard $before, VCard $after, array $arguments): array {
		$shown = ContactFields::sent($arguments);
		$changes = [];
		foreach ($after->children() as $entry) {
			if (!$entry instanceof Property || in_array($entry->name, self::DESCRIPTIONS, true)
				|| isset($shown[self::DETAILS[$entry->name] ?? ''])) {
				continue;
			}
			$from = EntryLabel::read($before, $entry);
			$to = EntryLabel::read($after, $entry);
			if ($from !== $to) {
				$changes[] = ['property' => (string)$entry->name, 'value' => self::value($entry),
					'before' => VisibleText::markControls($from), 'after' => VisibleText::markControls($to)];
			}
		}
		return $changes;
	}

	/**
	 * @param Property $entry entry of a card
	 * @return string its filled components as one display text, or '' for a file
	 */
	private static function value(Property $entry): string {
		$parts = $entry instanceof Binary ? [] : array_map(ComponentLists::text(...), $entry->getParts());
		return VisibleText::markControls(implode(', ', array_filter($parts, static fn (string $part): bool => trim($part) !== '')), multiline: true);
	}
}
