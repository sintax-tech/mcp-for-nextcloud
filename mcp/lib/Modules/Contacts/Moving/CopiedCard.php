<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\Modules\Contacts\Cards\CardLines;

/**
 * Says whether the card stored in the destination is the original, before the original is removed.
 *
 * Both texts are compared line by line as they are stored. Parsing them first would hide a difference: the parser reads
 * `Dias,Silva` (two family names) and `Dias\,Silva` (one) as the same text. Any difference {@see CardLines} keeps, even a
 * harmless one, counts as a different card, because the answer decides a deletion.
 */
final class CopiedCard {
	/**
	 * @param string $original vCard read from the source
	 * @param string $stored vCard read back from the destination
	 * @return bool whether both hold exactly the same properties, parameters and values
	 */
	public function matches(string $original, string $stored): bool {
		return $original === $stored || CardLines::of($original) === CardLines::of($stored);
	}
}
