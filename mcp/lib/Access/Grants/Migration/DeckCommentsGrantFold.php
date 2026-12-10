<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Deck Full access when the preset gains comment grants. */
final class DeckCommentsGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.7.0-deck-comments';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'deck_comments';

	/** The operations stored by Deck Full through 1.6.0. */
	private const PREVIOUS_FULL = ['read', 'create', 'edit', 'move', 'delete', 'labels'];
	/** New operations in matrix order. */
	private const ADDED = ['comments.read', 'comments.write'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @return GrantFold Deck Full upgrade with no new permissions. */
	public static function fold(): GrantFold {
		$preset = new PresetGrantFold(self::NOTICE, self::PREVIOUS_FULL, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'deck', [], $defaults, preset: $preset);
	}
}
