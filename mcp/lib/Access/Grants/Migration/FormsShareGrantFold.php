<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Forms Full access when the preset gains sharing access. */
final class FormsShareGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-forms-share';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'forms_share';

	/** The operations stored by Forms Full before sharing. */
	private const PREVIOUS_FULL = ['read', 'results', 'create', 'edit', 'settings'];
	/** New operations in matrix order. */
	private const ADDED = ['share'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @return GrantFold Forms Full upgrade with no new permissions. */
	public static function fold(bool $fromBeforeSettings = false): GrantFold {
		$prior = $fromBeforeSettings ? array_slice(self::PREVIOUS_FULL, 0, -1) : self::PREVIOUS_FULL;
		$preset = new PresetGrantFold(self::NOTICE, $prior, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'forms', [], $defaults, preset: $preset);
	}
}
