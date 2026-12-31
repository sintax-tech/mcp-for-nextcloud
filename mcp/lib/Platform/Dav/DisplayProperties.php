<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;

use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component;
use Sabre\VObject\Property\Binary;

/** Marks named text properties of an output copy, before Sabre escapes and folds the lines. */
final class DisplayProperties {
	/**
	 * @param list<string> $labels display properties
	 * @param list<string> $bodies multiline display properties
	 * @return bool whether the display copy changed
	 */
	public static function mark(Component $copy, array $labels, array $bodies): bool {
		$changed = false;
		foreach ($copy->children() as $property) {
			if (!$property instanceof \Sabre\VObject\Property) {
				continue;
			}
			$multiline = in_array($property->name, $bodies, true);
			if (!$property instanceof Binary && ($multiline || in_array($property->name, $labels, true) || str_starts_with($property->name, 'X-'))) {
				$stored = $property->getParts();
				$parts = $stored;
				// A component of N or ADR may itself be a list of texts.
				array_walk_recursive($parts, static function (mixed &$part) use ($multiline): void {
					$part = is_string($part) ? VisibleText::markControls($part, $multiline) : $part;
				});
				if ($parts !== $stored) {
					$property->setParts($parts);
					$changed = true;
				}
			}
			if (isset($property['CN'])) {
				$name = (string)$property['CN'];
				$marked = VisibleText::markControls($name);
				if ($name !== $marked) {
					$property['CN'] = $marked;
					$changed = true;
				}
			}
		}
		return $changed;
	}
}
