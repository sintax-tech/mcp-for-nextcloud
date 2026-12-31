<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Files\Reorganization\FolderContent;

/** Words of a folder that changes directory while an exclusion tag is configured. */
final class FolderMoveMessages {
	/** Added to the descriptions of the tools that move folders. */
	public const TOOL = ' While a tag is excluded from MCP access, a folder changes directory only when everything inside it can be '
		. 'checked and nothing is excluded; confirm with the plan_state of its plan.';

	/** One text for every cause: naming the cause would tell that something excluded is inside. @return string refusal */
	public static function refused(): string {
		return Translator::t('The folder was not moved. While at least one system tag is configured as “Excluded from MCP access”, a folder can change directory through this connector only when everything inside it can be checked and nothing is excluded. An excluded item, an item that cannot be read, a share or storage mounted there, advanced Team folder permissions or too many items prevent it. This answer does not say which one applies. Use the Nextcloud Files interface to move the folder.');
	}

	/** @return string the folder moved and the check after it did not prove its content */
	public static function unconfirmed(): string {
		return Translator::t('The folder was moved, but it could not be confirmed that nothing inside it is excluded from MCP access. Something may have changed during the move. Nothing was undone. Check the folder in the Nextcloud Files interface.');
	}

	/** @return string the folder is clean, but not what the approved plan described */
	public static function changed(): string {
		return Translator::t('The folder was not moved. Since the plan, it stopped being empty or became empty, or the exclusion tags changed. Ask for a new plan and review it before confirming.');
	}

	/** @return string warning of a plan shown again because the approved one no longer fits */
	public static function planChanged(): string {
		return Translator::t('Nothing was moved. The folder or the exclusion tags changed since the plan, or the call did not include its plan_state. Review the new plan before confirming.');
	}

	/** @param FolderContent $content what the check before the move found @return string what the plan verified */
	public static function planned(FolderContent $content): string {
		return self::found($content->items()) . ' ' . Translator::t('Everything is checked again when the folder moves, while Nextcloud blocks new items in it.') . ' ' . self::limit();
	}

	/** @param FolderContent $content what the check under the lock found @return string what the receipt verified */
	public static function moved(FolderContent $content): string {
		return self::found($content->items()) . ' ' . Translator::t('This was checked while Nextcloud blocked new items in the folder, and again after the move.') . ' ' . self::limit();
	}

	/** @param int $items items found @return string result of the check */
	public static function found(int $items): string {
		return $items === 0 ? Translator::t('The folder is empty.')
			: Translator::n('%n item inside the folder was checked and is not excluded from MCP access.', '%n items inside the folder were checked and none is excluded from MCP access.', $items);
	}

	/** @return string what no check here can see */
	public static function limit(): string {
		return Translator::t('Nextcloud does not block tags during a move, so a tag added afterwards is not noticed. Neither are changes made directly on the storage, by “occ files:scan” or by an app that bypasses the Nextcloud file locks.');
	}
}
