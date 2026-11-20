<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages for Files favorites. */
final class FavoriteMessages {
	/** Static texts only. */
	private function __construct() {
	}

	/** @return string description of files_list_favorites */
	public static function listFavoritesTool(): string {
		return 'List the user\'s own favorite files and folders, one page at a time in path order, as Nextcloud keeps them for '
			. 'this user (never someone else\'s favorites, also on shared files). Each entry is the same as in files_list, '
			. 'whose favorite field also tells, for any listed file, whether it is a favorite (true, false, or null when '
			. 'Nextcloud cannot tell). Favorites hidden from MCP, removed or no longer reachable are left out and never '
			. 'counted. next_offset gives the offset of the next page and is null on the last one; complete is false when '
			. 'the user has more favorites than one call looks at. If Nextcloud cannot read the favorites the call fails '
			. 'instead of answering an empty list. Read-only.';
	}

	/** @return string description of the limit parameter of files_list_favorites */
	public static function limit(): string {
		return 'Maximum number of favorites in this page.';
	}

	/** @return string description of the offset parameter of files_list_favorites */
	public static function offset(): string {
		return 'Favorites to skip; use the next_offset of the previous page.';
	}

	/** @return string refusal when Nextcloud cannot read the user's favorites */
	public static function unavailable(): string {
		return Translator::t('Nextcloud could not read your favorites right now. Nothing was changed; try again later.');
	}
}
