<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Forms Full access when the preset gains public link access. */
final class FormsLinkGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-forms-link';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'forms_link';

	/** The operations stored by Forms Full before public links. */
	private const PREVIOUS_FULL = ['read', 'results', 'create', 'edit', 'settings', 'share'];
	/** New operations in matrix order. */
	private const ADDED = ['link'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/**
	 * @param bool $fromBeforeSettings Whether this upgrade also adds settings.
	 * @param bool $fromBeforeShare Whether this upgrade also adds direct sharing.
	 * @return GrantFold Forms Full upgrade with no new permissions.
	 */
	public static function fold(bool $fromBeforeSettings = false, bool $fromBeforeShare = false): GrantFold {
		$pending = array_filter(['settings' => $fromBeforeSettings, 'share' => $fromBeforeShare]);
		$prior = array_values(array_diff(self::PREVIOUS_FULL, array_keys($pending)));
		$preset = new PresetGrantFold(self::NOTICE, $prior, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'forms', [], $defaults, preset: $preset);
	}
}
