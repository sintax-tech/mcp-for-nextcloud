<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/** Keeps board organization denied for existing Deck Full policies. */
final class DeckBoardsGrantFold {
	/** Persisted id of the board management migration. */
	public const ID = '1.8.0-deck-boards';
	/** Review notice shown to admins of existing Full policies. */
	public const NOTICE = 'deck_boards';

	/** Static migration definition. */
	private function __construct() {}

	/** @param bool $beforeShare The same upgrade introduces board sharing.
	 * @param bool $beforeComments The same upgrade introduces comments.
	 * @return GrantFold Fold with the Full preset of the previously installed release. */
	public static function fold(bool $beforeShare = false, bool $beforeComments = false): GrantFold {
		$previous = $beforeComments ? DeckCommentsGrantFold::PREVIOUS_FULL
			: DeckShareGrantFold::PREVIOUS_FULL;
		if (!$beforeShare) {
			$previous[] = 'share';
		}
		$preset = new PresetGrantFold(self::NOTICE, $previous, ['boards']);
		$defaults = array_replace(array_fill_keys($preset->sources(), false), ['read' => true]);
		return new GrantFold(self::ID, 'deck', [], $defaults, preset: $preset);
	}
}
