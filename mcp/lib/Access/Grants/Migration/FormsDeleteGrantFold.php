<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Forms Full access when the preset gains permanent deletion. */
final class FormsDeleteGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-forms-delete';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'forms_delete';

	/** The operations stored by Forms Full before the destructive grant. */
	private const PREVIOUS_FULL = ['read', 'results', 'create', 'edit', 'settings', 'share', 'link'];
	/** New operations in matrix order. */
	private const ADDED = ['delete'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/**
	 * @param bool $fromBeforeSettings Whether this upgrade also adds settings.
	 * @param bool $fromBeforeShare Whether this upgrade also adds direct sharing.
	 * @param bool $fromBeforeLink Whether this upgrade also adds public links.
	 * @return GrantFold Forms Full upgrade with no new permissions.
	 */
	public static function fold(bool $fromBeforeSettings = false, bool $fromBeforeShare = false, bool $fromBeforeLink = false): GrantFold {
		$pending = array_filter(['settings' => $fromBeforeSettings, 'share' => $fromBeforeShare, 'link' => $fromBeforeLink]);
		$prior = array_values(array_diff(self::PREVIOUS_FULL, array_keys($pending)));
		$preset = new PresetGrantFold(self::NOTICE, $prior, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'forms', [], $defaults, preset: $preset);
	}
}
