<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

use InvalidArgumentException;
use OCA\Mcp\Db\ResourceScopeMapper;

/**
 * The raw value a receipt stores for one resource scope cell (contracts B.4): null for unrestricted, or the JSON list
 * of the scope's resource ids in the canonical order of the module's family ('[]' is restricted to nothing). For
 * files, calendar and tasks the encoding is ascending numeric, byte-identical to the receipts of earlier releases.
 */
final class ScopeValue {
	/** Not instantiable: pure encoding. */
	private function __construct() {}

	/**
	 * @param list<string>|null $items canonical ids of the module's family, unique, or null for unrestricted
	 * @param string $module scope module, one of ScopeFamilies::modules()
	 * @return string|null the raw value: null, or the JSON list in the family's canonical order
	 * @throws InvalidArgumentException for a module outside ScopeFamilies
	 */
	public static function encode(?array $items, string $module): ?string {
		$identity = ScopeFamilies::for($module);
		if ($items === null) {
			return null;
		}
		usort($items, $identity->compare(...));
		return json_encode(array_values($items), JSON_THROW_ON_ERROR);
	}

	/**
	 * @param string|null $value raw value as stored in a receipt
	 * @param string $module scope module the value belongs to
	 * @return list<string>|null|false the ids (null for unrestricted), or false when the value is not the canonical
	 *         value of the module's family, or the module is not a scope family
	 */
	public static function decode(?string $value, string $module): array|null|false {
		try {
			$identity = ScopeFamilies::for($module);
		} catch (InvalidArgumentException) {
			return false;
		}
		if ($value === null) {
			return null;
		}
		$items = json_decode($value, true);
		if (!is_array($items) || !array_is_list($items) || count($items) > ResourceScopeMapper::MAX_ITEMS) {
			return false;
		}
		foreach ($items as $id) {
			if (!is_string($id) || !$identity->accepts($id)) {
				return false;
			}
		}
		// Canonical form only: sorted, unique and encoded exactly as encode() does.
		return count(array_unique($items)) === count($items) && self::encode($items, $module) === $value ? $items : false;
	}
}
