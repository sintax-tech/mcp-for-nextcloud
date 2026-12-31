<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages for Files editing. */
final class EditingMessages {
	/** @return string description of files_edit */
	public static function editTool(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::editTool();
	}

	/** @return string description of files_replace */
	public static function replaceTool(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::replaceTool();
	}

	/** @return string description of the content parameter of files_edit */
	public static function content(): string {
		return 'Complete new content (UTF-8)';
	}

	/** @return string description of the old parameter of files_replace */
	public static function oldSnippet(): string {
		return 'Snippet to replace; must appear exactly once in the file';
	}

	/** @return string description of the new parameter of files_replace */
	public static function newSnippet(): string {
		return 'Replacement text for the specified snippet';
	}

	/**
	 * @return string the plan of files_edit
	 */
	public static function planEdit(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::planEdit();
	}

	/**
	 * @return string the plan of files_replace
	 */
	public static function planReplace(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::planReplace();
	}

	/**
	 * @return string what the backup taken by a write gives back
	 */
	public static function planBackupConsequence(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::planBackupConsequence();
	}

	/** @return string a non-text file */
	public static function notText(): string {
		return Translator::t('Only text files can be edited via MCP.');
	}

	/** @return string an edit inside the backup folder */
	public static function backupPath(): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::backupPath();
	}

	/**
	 * @param int $limit maximum accepted size in bytes
	 * @return string a content over the edit limit
	 */
	public static function editTooLarge(int $limit): string {
		return Translator::t('Content exceeds the edit limit of %s bytes.', [(string)$limit]);
	}

	/**
	 * @param int $limit largest original replaced, in bytes
	 * @return string the refusal of an original over the read limit
	 */
	public static function originalTooLarge(int $limit): string {
		return Translator::t('The file being changed is larger than the read limit of %s. Nothing was written. Use files_checkout to edit it.', [PlanFormatting::bytes($limit)]);
	}

	/**
	 * The `plan_state` argument of a write over an existing file. Fixed English, as every module schema.
	 *
	 * @return string the description the model reads in the schema
	 */
	public static function planStateParameter(): string {
		return 'Opaque value of the plan. Send it back unchanged together with confirm: true. If the file changed since the plan, nothing is written and the answer is a conflict: ask for a new plan.';
	}

	/** @return string the refusal of a replacement on a server without native file locking */
	public static function lockingUnavailable(): string {
		return Translator::t('Changing the content of a file needs the file locking of the server, which is unavailable here; nothing was changed. An administrator can enable file locking.');
	}

	/**
	 * @param string $backup path of the verified copy of the original
	 * @param bool $holds whether that copy was found to hold the original
	 * @return string a failed write, naming where the original still is
	 */
	public static function writeFailed(string $backup, bool $holds = true): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::writeFailed($backup, $holds);
	}

	/**
	 * @param string $backup Verified pre-write copy, or empty when MCP copies are suspended.
	 * @param bool $holds whether that copy was found to hold the original
	 * @return string A completed write whose current state could not be confirmed.
	 */
	public static function writeUnconfirmed(string $backup, bool $holds = true): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::writeUnconfirmed($backup, $holds);
	}

	/**
	 * @param string $backup user-relative path of the backup taken before the refused write
	 * @param bool $holds whether that copy was found to hold the original
	 * @return string closing sentence of a lock refusal that came after the backup
	 */
	public static function originalKept(string $backup, bool $holds = true): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::originalKept($backup, $holds);
	}

	/** @return string versioning is off for the user */
	public static function versioningOff(): string {
		return Translator::t('Editing blocked: file versioning (files_versions) is not active.');
	}

	/** @return string the snippet given to files_replace does not occur */
	public static function snippetMissing(): string {
		return \OCA\Mcp\Platform\Text\SnippetMessages::missing();
	}

	/** @return string the snippet given to files_replace is not text we can locate in the file */
	public static function snippetNotUtf8(): string {
		return \OCA\Mcp\Platform\Text\SnippetMessages::notUtf8();
	}

	/**
	 * The search stops at the second occurrence, so the message gives no count.
	 * @return string the snippet given to files_replace or notes_edit is ambiguous
	 */
	public static function snippetAmbiguous(): string {
		return \OCA\Mcp\Platform\Text\SnippetMessages::ambiguous();
	}
}
