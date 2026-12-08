<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Consequences specific to the native copy-and-remove move across storages. */
final class CrossStorageMessages {
	/** @return string unsupported cross-storage mount boundary */
	public static function unsupported(): string {
		return Translator::t('Cross-storage moves are limited to your personal folder and Team folders. Received shares, federated shares and external storages are not supported.');
	}

	/** @return string explicit source removal and partial-failure warning */
	public static function removal(): string {
		return Translator::t('Nextcloud may copy the item and then remove the source without putting it in the trash. If the move fails midway, the destination may contain a partial copy. The source cannot be recovered from the trash.');
	}

	/** @return string metadata continuity depends on native storage and app behavior */
	public static function metadata(): string {
		return Translator::t('The native move normally preserves the file ID. Versions, shares, comments, visible tags and your favorite may not follow on every storage or app backend. Deck cards and Talk file conversations depend on the file ID: if it changes, their links may stop pointing to the file. The receipt reports what could be measured.');
	}

	/** @return string no descendant metadata is claimed by a node-level count */
	public static function nodeOnly(): string {
		return Translator::t('Counts describe this item only. Metadata of files inside a folder was not counted. An unavailable count does not mean zero.');
	}

	/** @return string deliberate refusal to undo copy-and-remove operations */
	public static function cannotUndo(): string {
		return Translator::t('A batch containing a cross-storage move cannot be undone with files_undo_batch. Undo refuses the whole batch before any change. To move an item back, request a new move with files.move and files.move_across and review its consequences.');
	}

	/** @return string measured failure, with no automatic removal or retry */
	public static function failed(): string {
		return Translator::t('The cross-storage move failed. Source and destination presence are reported where readable; destination completeness is unknown. Nothing was cleaned up, retried or rolled back.');
	}
}
