<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

/** Which columns can name a related row: the same ones the Tables screen offers, a text line or a plain number. */
final class RelationLabel {
	/** Prevents construction of this static rule. */
	private function __construct() {
	}

	/** @param array<string, mixed> $column serialized native column @return bool whether it can be the label of a relation */
	public static function allows(array $column): bool {
		return in_array([$column['type'] ?? '', $column['subtype'] ?? ''], [['text', 'line'], ['number', '']], true);
	}
}
