<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** One native boundary for saved table sorting, absent on the minimum Tables 2.0 metadata. */
final class TableSortRules {
	/**
	 * Older tables have no saved sort: Row2Mapper::findAll then receives no saved rules, as on the native 2.0 path.
	 * @param object $table Native table metadata.
	 * @return list<array<string,mixed>> Saved rules, or no rules when that metadata shape has no table sorting.
	 */
	public static function read(object $table): array {
		return method_exists($table, 'getSortArray') ? (array)$table->getSortArray() : [];
	}
}
