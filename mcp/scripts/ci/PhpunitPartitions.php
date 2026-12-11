<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

/** Builds selectors for explicit namespace groups and a final, complementary partition. */
final class PhpunitPartitions {
	/**
	 * Maps explicit directory groups to selectors and sends all remaining tests to the fallback.
	 * @param string $prefix Namespace preceding the top-level test folders.
	 * @param array<int|string,list<string>> $groups Explicit partition names and directories.
	 * @param string $fallback Partition for every identity outside the explicit groups.
	 * @param string $guard Optional regex assertion restricting all partitions to an existing profile.
	 * @return array<int|string,string> PHPUnit filters.
	 */
	public static function directories(string $prefix, array $groups, string $fallback, string $guard = ''): array {
		$filters = [];
		foreach ($groups as $partition => $directories) {
			$prefixes = array_map(static fn (string $directory): string => preg_quote($prefix . $directory . '\\', '~'), $directories);
			$filters[$partition] = implode('|', $prefixes);
		}
		$excluded = implode('|', $filters);
		$filters = array_map(static fn (string $pattern): string => '~^' . $guard . '(?:' . $pattern . ')~', $filters);
		$filters[$fallback] = '~^' . $guard . '(?!(?:' . $excluded . '))~';
		return $filters;
	}
}
