<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Preserves existing Deck Full access when the preset gains board sharing. */
final class DeckShareGrantFold {
	/** Fold ID recorded by native install and upgrade. */
	public const ID = '1.8.0-deck-share';
	/** Review notice ID presented to the administrator. */
	public const NOTICE = 'deck_share';

	/** The operations stored by Deck Full before board sharing. */
	private const PREVIOUS_FULL = ['read', 'create', 'edit', 'move', 'delete', 'labels', 'comments.read', 'comments.write'];
	/** New operations in matrix order. */
	private const ADDED = ['share'];

	/** Prevents instantiation of the immutable definition. */
	private function __construct() {}

	/** @param bool $fromBeforeComments Whether the same upgrade also adds the comment operations.
	 * @return GrantFold Deck Full upgrade with no new permissions. */
	public static function fold(bool $fromBeforeComments = false): GrantFold {
		$previous = $fromBeforeComments ? DeckCommentsGrantFold::PREVIOUS_FULL : self::PREVIOUS_FULL;
		$preset = new PresetGrantFold(self::NOTICE, $previous, self::ADDED);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'deck', [], $defaults, preset: $preset);
	}
}
