<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Tables Full access when the preset gains deleting rows and views. */
final class TablesDeleteGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-tables-delete';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'tables_delete';

	/** The operations stored by Tables Full before 1.8.0. */
	private const PREVIOUS_FULL = ['read', 'create', 'edit', 'schema', 'share'];
	/** New operations in matrix order. */
	private const ADDED = ['delete'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @return GrantFold Tables Full upgrade with no new permissions. */
	public static function fold(): GrantFold {
		$preset = new PresetGrantFold(self::NOTICE, self::PREVIOUS_FULL, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'tables', [], $defaults, preset: $preset);
	}
}
