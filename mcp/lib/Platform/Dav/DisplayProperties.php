<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;

use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component;

/** Marks named text properties of an output copy, before Sabre escapes and folds the lines. */
final class DisplayProperties {
	/** @param list<string> $labels display properties @param list<string> $bodies multiline display properties */
	public static function mark(Component $copy, array $labels, array $bodies): bool {
		$changed = false;
		foreach ([false => $labels, true => $bodies] as $multiline => $names) {
			foreach ($names as $name) {
				foreach ($copy->select($name) as $property) {
					$parts = $property->getParts();
					$marked = array_map(static fn (string $part): string => VisibleText::markControls($part, (bool)$multiline), $parts);
					if ($marked !== $parts) {
						$property->setParts($marked);
						$changed = true;
					}
				}
			}
		}
		return $changed;
	}
}
