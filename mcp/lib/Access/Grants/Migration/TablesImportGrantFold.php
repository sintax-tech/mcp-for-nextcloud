<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Tables Full access when the preset gains importing files. */
final class TablesImportGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-tables-import';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'tables_import';

	/** The operations stored by Tables Full before the import. */
	private const PREVIOUS_FULL = ['read', 'create', 'edit', 'schema', 'share', 'delete', 'apps'];
	/** New operations in matrix order. */
	private const ADDED = ['import_file'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/**
	 * @param bool $fromBeforeDelete Whether this upgrade also adds deleting.
	 * @param bool $fromBeforeApps Whether this upgrade also adds managing applications.
	 * @return GrantFold Tables Full upgrade with no new permissions.
	 */
	public static function fold(bool $fromBeforeDelete = false, bool $fromBeforeApps = false): GrantFold {
		$pending = array_filter(['delete' => $fromBeforeDelete, 'apps' => $fromBeforeApps]);
		$prior = array_values(array_diff(self::PREVIOUS_FULL, array_keys($pending)));
		$preset = new PresetGrantFold(self::NOTICE, $prior, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'tables', [], $defaults, preset: $preset);
	}
}
