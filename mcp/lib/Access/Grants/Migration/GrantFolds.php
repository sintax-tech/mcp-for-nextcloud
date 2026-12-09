<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/**
 * Every fold of stored grants this version applies, in order. A fold runs once per installation (GrantFoldRunner
 * records its id) and is never edited once released: a later change of the catalog adds a new fold with a new id.
 */
final class GrantFolds {
	/** Prevents instantiation of the immutable list. */
	private function __construct() {
	}

	/** @return list<GrantFold> the folds, validated against the current catalog when built */
	public static function all(): array {
		return [CalendarGrantFold::fold()];
	}
}
