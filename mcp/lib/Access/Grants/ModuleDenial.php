<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Names the deny-only user preference, independent of the catalog's operations and app availability. */
final class ModuleDenial {
	/** Administrative command operation for a whole module, outside the tool and group catalogs. */
	public const OPERATION = '*';
	private const PREFIX = 'deny_module_';

	/** @return string preference key for a known catalog module */
	public static function key(string $module): string {
		return self::PREFIX . $module;
	}

	/** @return bool whether the preference names the whole-module denial of a catalog module */
	public static function isKey(string $key): bool {
		return str_starts_with($key, self::PREFIX) && isset(GrantCatalog::CATALOG[substr($key, strlen(self::PREFIX))]);
	}
}
