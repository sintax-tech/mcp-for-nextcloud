<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Forms Full access when the preset gains settings access. */
final class FormsSettingsGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-forms-settings';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'forms_settings';

	/** The operations stored by Forms Full before 1.8.0. */
	private const PREVIOUS_FULL = ['read', 'results', 'create', 'edit'];
	/** New operations in matrix order. */
	private const ADDED = ['settings'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @return GrantFold Forms Full upgrade with no new permissions. */
	public static function fold(): GrantFold {
		$preset = new PresetGrantFold(self::NOTICE, self::PREVIOUS_FULL, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'forms', [], $defaults, preset: $preset);
	}
}
