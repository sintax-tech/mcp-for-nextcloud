<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Tables Full access when the preset gains managing applications. */
final class TablesAppsGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-tables-apps';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'tables_apps';

	/** The operations stored by Tables Full before 1.8.0. */
	private const PREVIOUS_FULL = ['read', 'create', 'edit', 'schema', 'share', 'delete'];
	/** New operations in matrix order. */
	private const ADDED = ['apps'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @param bool $fromBeforeDelete Whether deletion is also new on this upgrade. @return GrantFold Tables Full upgrade with no new permissions. */
	public static function fold(bool $fromBeforeDelete = false): GrantFold {
		$preset = new PresetGrantFold(self::NOTICE, $fromBeforeDelete ? array_slice(self::PREVIOUS_FULL, 0, -1) : self::PREVIOUS_FULL, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'tables', [], $defaults, preset: $preset);
	}
}
