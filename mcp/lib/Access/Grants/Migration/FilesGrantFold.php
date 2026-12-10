<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Makes the expanded Files Full preset reviewable while preserving existing grants. */
final class FilesGrantFold {
	/** Fold ID recorded on native upgrade and fresh installation. */
	public const ID = '1.6.0-files-full';
	/** Stored review notice ID for the expanded Files preset. */
	public const NOTICE = 'files_full';

	/**
	 * Files Full as stored by 1.5.x. The separate cross-storage level also contained these operations.
	 * Office editing, added to Full during 1.6.0 development, did not exist in 1.5.x.
	 */
	private const PREVIOUS_FULL = ['read', 'edit', 'create', 'move', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites'];
	/** Operations added to the preset, in matrix order. */
	private const ADDED = ['move_across', 'import_url'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @return GrantFold The Files Full preset fold. */
	public static function fold(): GrantFold {
		$preset = new PresetGrantFold(self::NOTICE, self::PREVIOUS_FULL, self::ADDED);
		// The code default was Read, and there is no stored installation-wide Files preset.
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'files', [], $defaults, preset: $preset);
	}
}
