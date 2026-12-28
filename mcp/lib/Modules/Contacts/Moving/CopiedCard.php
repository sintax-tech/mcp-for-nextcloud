<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;

/** Tells whether the card stored in the destination still holds everything the original had. */
final class CopiedCard {
	/** Properties the server may rewrite when it stores a card. */
	private const REWRITTEN = ['PRODID', 'REV'];

	/** @param ContactCard $cards vCard parser */
	public function __construct(private ContactCard $cards) {}

	/**
	 * @param string $original vCard read from the source
	 * @param string $stored vCard read back from the destination
	 * @return bool whether every property of the original is there, unchanged, the UID included
	 */
	public function matches(string $original, string $stored): bool {
		if ($original === $stored) {
			return true;
		}
		try {
			$kept = array_count_values($this->lines($stored));
			$expected = array_count_values($this->lines($original));
		} catch (ToolFailure) {
			return false;
		}
		foreach ($expected as $line => $count) {
			if (($kept[$line] ?? 0) < $count) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $vcard serialized card
	 * @return list<string> its properties, serialized the same way for both sides
	 * @throws ToolFailure when the card cannot be read
	 */
	private function lines(string $vcard): array {
		$lines = [];
		foreach ($this->cards->parse($vcard)->children() as $property) {
			if (!in_array($property->name, self::REWRITTEN, true)) {
				$lines[] = $property->serialize();
			}
		}
		return $lines;
	}
}
