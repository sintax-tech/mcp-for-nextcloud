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

	/** @return string description of files_replace_base64, read by the model and therefore fixed English */
	public static function replaceBase64Tool(): string {
		return 'Replace the WHOLE content of an existing file of any type (pdf, image, docx, zip) with base64-encoded '
			. 'bytes passed inline, binary-stable for any MCP client without client-side network access. Without '
			. 'confirm: true it returns the plan; with confirm: true the file is overwritten in place: the same file '
			. 'id keeps its Nextcloud version history (files_versions stores the previous content as a new version), '
			. 'and a verified pre-write copy is kept in the configured backup folder unless the administrator suspended '
			. 'copies. Send the etag of the plan: a file changed in between aborts the write. The decoded content is '
			. 'checked against the upload limit before anything is written. Needs files.edit and files_versions. For a '
			. 'new file use files_upload_base64. Outside your personal folder ask the user and retry with confirm_shared.';
	}

	/** @return string the plan of files_replace_base64 */
	public static function planReplaceBase64(): string {
		return Translator::t('Nothing was changed. After your approval the file is replaced whole with the decoded base64 content.');
	}

	/** @return string the refusal of a confirmed replacement without the planned ETag */
	public static function replaceEtagRequired(): string {
		return Translator::t('Confirm the replacement with the ETag from its plan.');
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
	 * @param string $backup path of the verified copy of the original
	 * @return string a failed write, naming where the original still is
	 */
	public static function writeFailed(string $backup): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::writeFailed($backup);
	}

	/**
	 * @param string $backup Verified pre-write copy, or empty when MCP copies are suspended.
	 * @return string A completed write whose current state could not be confirmed.
	 */
	public static function writeUnconfirmed(string $backup): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::writeUnconfirmed($backup);
	}

	/**
	 * @param string $backup user-relative path of the backup taken before the refused write
	 * @return string closing sentence of a lock refusal that came after the backup
	 */
	public static function originalKept(string $backup): string {
		return \OCA\Mcp\Modules\Files\Backups\BackupMessages::originalKept($backup);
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
