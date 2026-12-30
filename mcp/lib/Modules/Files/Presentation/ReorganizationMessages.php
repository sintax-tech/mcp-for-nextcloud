<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages for Files reorganization. */
final class ReorganizationMessages {
	/** Published on the single move only if the caller can use the batch. */
	public const PREFER_BATCH = 'For several moves in one reorganization, prefer files_move_batch and keep the requested order. Plan cross-storage moves and moves outside the personal folder separately.';

	/** @param list<string> $paths Visible user-relative folders created before the operation stopped. */
	public static function foldersCreatedBeforeFailure(array $paths): string {
		return Translator::t('Folders created before the operation stopped: %s.', [implode(', ', $paths)]);
	}

	/** @return string description of files_move_batch */
	public static function batchTool(): string {
		return 'Use this for several coordinated file or folder moves, optionally creating destination folders. Keep them in the requested order. '
			. 'For a single move, use the single-item tool. Without confirm: true writes nothing '
			. 'and returns the full plan: what would succeed, what conflicts, what Nextcloud denies, what belongs '
			. 'to someone else, and which folders would be created. With confirm: true it executes in order, '
			. 'creates the folders beforehand and returns a batch_id to undo with files_undo_batch. An item '
			. 'failing midway halts the batch: items already moved remain recorded and can be undone, and '
			. 'unattempted items are returned as not_attempted. Cross-storage items (personal folder and Team folders only) additionally require files.move_across, '
			. 'may remove the source without trash recovery, and prevent files_undo_batch from undoing the batch.' . FolderMoveMessages::TOOL;
	}

	/** @return string description of files_undo_batch */
	public static function undoTool(): string {
		return 'Undo a files_move_batch that contains no cross-storage moves, returning each node to its source path in reverse order. '
			. 'Before making any changes checks the whole batch: if any item is no longer what the '
			. 'batch placed at destination, if the source path is already occupied, or if permissions changed, '
			. 'nothing is undone and the response identifies the blocking item. Removes only empty folders that the '
			. 'batch itself created; a folder with content is preserved and listed in kept_dirs.' . FolderMoveMessages::TOOL;
	}

	/** @return string files_move_batch executed without confirm: true */
	public static function batchNeedsConfirm(): string {
		return Translator::t('files_move_batch with dry_run: false requires confirm: true.');
	}

	/** @return string an unexpected failure while moving one item of a batch */
	public static function moveFailed(): string {
		return Translator::t('Failed to move the item.');
	}

	/** @return string an item that may or may not have gone back */
	public static function moveUncertain(): string {
		return Translator::t('It could not be confirmed whether this item was moved. Check both places in the Nextcloud Files interface before trying again.');
	}

	/** @return string an item of an undo that may already be back */
	public static function undoUncertain(): string {
		return Translator::t('It could not be confirmed whether this item went back. It will not be tried again. Check it in the Nextcloud Files interface.');
	}

	/** @return string a batch that does not exist, is not this user's, or is past its lifetime */
	public static function batchNotFound(): string {
		return Translator::t('Batch not found.');
	}

	/** @return string a batch that was already undone */
	public static function batchAlreadyUndone(): string {
		return Translator::t('This batch has already been undone.');
	}

	/** @return string a batch whose undo would touch an item hidden from the MCP tools, without naming it */
	public static function batchHasHiddenItem(): string {
		return Translator::t('This batch can no longer be undone because one of its items is not available to the MCP tools. Nothing was undone.');
	}

	/** @return string a node at the destination that is not the one the batch moved */
	public static function notTheBatchNode(): string {
		return Translator::t('The item is no longer what this batch moved; nothing was undone.');
	}

	/** @return string description of files_mkdir */
	public static function mkdirTool(): string {
		return 'Create a folder, including intermediate levels when missing. Refuses if destination '
			. 'already exists and never deletes existing contents. If destination is outside your personal '
			. 'folder, ask the user first and retry with confirm_shared.';
	}

	/** @return string description of files_copy */
	public static function copyTool(): string {
		return 'Copy a file or folder to another path, creating a new node with a new id. Never '
			. 'overwrites the destination. The copy is an independent node: does not preserve source id, versions, '
			. 'or shares. Capped at ' . \OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits::NODES . ' items and '
			. \OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits::BYTES . ' bytes, measured before copying. If source or destination '
			. 'is outside your personal folder, ask the user first and retry with confirm_shared.';
	}

	/** @return string description of files_move */
	public static function moveTool(): string {
		return 'Move or rename a file or folder without overwriting the destination. Reports measured IDs, versions '
			. 'and shares before and after. Crossing storages (personal folder and Team folders only) additionally requires files.move_across: the native move '
			. 'may copy then remove the source without trash recovery. Review the preview for metadata and link risks. '
			. 'If source or destination is outside your personal folder, ask the user first and retry with confirm_shared.' . FolderMoveMessages::TOOL;
	}

	/**
	 * @return string the plan of files_mkdir
	 */
	public static function planMkdir(): string {
		return Translator::t('Nothing was changed. After your approval the folders below are created.');
	}

	/**
	 * @return string the plan of files_copy
	 */
	public static function planCopy(): string {
		return Translator::t('Nothing was changed. After your approval the item below is copied to the destination, as a new independent copy.');
	}

	/**
	 * @return string the plan of files_move
	 */
	public static function planMove(): string {
		return Translator::t('Nothing was changed. After your approval the item below moves to the destination, keeping its id, its versions and its shares.');
	}

	/**
	 * @return string the plan of files_move_batch
	 */
	public static function planBatch(): string {
		return Translator::t('Nothing was changed. After your approval the items below are moved in the order shown and the folders are created. The run returns a batch_id that undoes it.');
	}

	/**
	 * @return string the plan of files_undo_batch
	 */
	public static function planUndoBatch(): string {
		return Translator::t('Nothing was changed. After your approval each item below goes back to where the batch took it from, and only the empty folders the batch created are removed.');
	}

	/** @return string something already sits where a folder would go */
	public static function crossStorage(): string {
		return Translator::t('Moving across different storages requires the administrator to enable files.move_across in addition to files.move.');
	}

	/**
	 * @param int $conflicts how many items clash with what is already there
	 * @param int $denied how many items Nextcloud will not let the user touch
	 * @return string a batch whose plan still has blocked items
	 */
	public static function batchNotOk(int $conflicts, int $denied): string {
		return Translator::t('The plan has %s conflict(s) and %s item(s) without permission; call it again without confirm, fix the list and try again. Nothing was moved.', [(string)$conflicts, (string)$denied]);
	}

	/** @return string a folder moved into itself or into one of its own subfolders */
	public static function folderIntoItself(): string {
		return Translator::t('Cannot move a folder into itself.');
	}

	/**
	 * @param int $limit ceiling in nodes
	 * @return string a copy whose source is larger than the node ceiling
	 */
	public static function copyTooManyNodes(int $limit): string {
		return Translator::t('The copy would exceed %s items; nothing was copied. Choose a smaller folder.', [(string)$limit]);
	}

	/**
	 * @param int $limit ceiling in bytes
	 * @return string a copy whose source is larger than the byte ceiling
	 */
	public static function copyTooLarge(int $limit): string {
		return Translator::t('The copy would exceed %s bytes; nothing was copied. Choose a smaller folder.', [(string)$limit]);
	}
}
