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
			. 'counted. next_offset gives the offset of the next page and is null on the last one. If Nextcloud cannot read '
			. 'the favorites the call fails instead of answering an empty list. Read-only.';
	}

	/** @return string description of the personal write */
	public static function setFavoriteTool(): string {
		return 'Set whether one readable file or folder is in your own favorites: favorite must be explicitly true or false. '
			. 'First call without confirm for the current and requested state, then send confirm:true and that plan_state. '
			. 'Only your favorites change, including on received read-only shares; the owner and other users are untouched. '
			. 'No content change, deletion, UPDATE permission or confirm_shared. Requires the separate files.favorites grant '
			. '(denied by default). Revalidates access, grant and state before one native attempt; no-op, changed, not_changed '
			. 'and uncertain outcomes are distinct. favorite in the receipt is the fresh read-back or null when unknown; '
			. 'verified is true only when that read-back matches the requested state. No automatic retry.';
	}

	/** @return string explicit desired state parameter */
	public static function favorite(): string {
		return 'true to add this item to your own favorites; false to remove it. Required; never toggles implicitly.';
	}

	/** @return string personal scope of the effect, on shared items too */
	public static function personalOnly(): string {
		return Translator::t('Only your favorites change, even on a received read-only share. The file content and other users’ favorites stay unchanged; nothing is deleted.');
	}

	/** @return string stale plan notice */
	public static function planChanged(): string {
		return Translator::t('The item or your favorite state changed since the plan. Nothing was changed by this call; review the new plan.');
	}

	/** @return string refusal of the new write grant */
	public static function notAllowed(): string {
		return Translator::t('You are not allowed to change favorites through MCP.');
	}

	/** @return string unknown read-back after an attempt */
	public static function writeUncertain(): string {
		return Translator::t('Nextcloud could not confirm your favorite state after the attempt. Check your favorites before trying again.');
	}

	/** @return string safe message when the native acknowledgment and observed state require attention */
	public static function readBack(): string {
		return Translator::t('The favorite change was not confirmed normally. The receipt shows the state read back from Nextcloud; nothing was retried.');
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
