<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

/**
 * Whether the saved filter of a view gives everyone the same rows. Tables authorizes a relation as its author, but resolves
 * the filter of the related view as whoever reads the relation: with a value such as @me, that person would receive rows that
 * the author never saw. Only literal values and the placeholders Tables itself lists as independent of the user are stable; a
 * filter that cannot be read, or a placeholder that is not known here, counts as dependent.
 */
final class ViewFilterAudience {
	/** Placeholders that Tables 2.4.0 and 2.5.0 resolve without the user. */
	private const STABLE = ['checked', 'unchecked', 'stars-0', 'stars-1', 'stars-2', 'stars-3', 'stars-4', 'stars-5',
		'datetime-date-today', 'datetime-date-start-of-year', 'datetime-date-start-of-month', 'datetime-date-start-of-week',
		'datetime-time-now', 'datetime-now', 'datetime-exact-date', 'datetime-days-ahead', 'datetime-days-ago'];

	/** Prefixes of the values that name an option or a related row. */
	private const STABLE_PREFIXES = ['@selection-id-', '@relation-id-'];

	/** Prevents construction of this pure check. */
	private function __construct() {
	}

	/** @param string|null $filter Saved filter as stored, null without one. @return bool Whether its rows may change with the person who reads them. */
	public static function dependsOnReader(?string $filter): bool {
		if ($filter === null || trim($filter) === '') return false;
		$groups = json_decode($filter, true, 32);
		if (!is_array($groups)) return true;
		foreach ($groups as $group) {
			if (!is_array($group)) return true;
			foreach ($group as $rule) {
				if (!is_array($rule) || !array_key_exists('value', $rule) || !self::stable($rule['value'])) return true;
			}
		}
		return false;
	}

	/** @param mixed $value Value of a rule, or one of its list. @return bool Whether it means the same for everyone. */
	private static function stable(mixed $value): bool {
		if (is_array($value)) return array_filter($value, static fn (mixed $item): bool => !self::stable($item)) === [];
		if (!is_string($value) || !str_starts_with($value, '@')) return true;
		foreach (self::STABLE_PREFIXES as $prefix) if (str_starts_with($value, $prefix)) return true;
		return in_array(ltrim(explode(':', $value, 2)[0], '@'), self::STABLE, true);
	}
}
