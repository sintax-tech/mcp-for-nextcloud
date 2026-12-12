<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Tool descriptions, parameter descriptions and user messages for Files creation. */
final class CreationMessages {
	/** @return string description of files_upload, read by the model and therefore fixed English */
	public static function uploadTool(): string {
		return 'Create a NEW file of any type (docx, xlsx, pdf, image, zip) that you generated locally, without passing '
			. 'its content through the model. Without confirm: true it returns the plan; with confirm: true it returns '
			. 'uploadUrl, a single-use link valid for 15 minutes and bound to you and this path. Send the bytes with '
			. 'curl -sS -T /tmp/file -X PUT -H "Content-Type: application/octet-stream" "$UPLOAD_URL"; the answer '
			. 'carries path, size, etag and fileId. Never overwrites a file with content: an existing name is refused, so use '
			. 'files_checkout to replace an existing file. For a small text file use files_create. The folder must '
			. 'exist (files_mkdir creates it); outside your personal folder ask the user and retry with confirm_shared.';
	}

	/** @return string description of files_create, read by the model and therefore fixed English */
	public static function createTool(): string {
		return 'Create a NEW small text file with its content inline: ' . implode(', ', array_map(
			static fn (string $extension): string => '.' . $extension, \OCA\Mcp\Modules\Files\Creation\FileCreation::TEXT_EXTENSIONS))
			. ', up to 1 MB of UTF-8. Never overwrites a file with content: an existing name is refused (use files_edit or files_checkout '
			. 'to change it). For any other type or a larger file use files_upload. The folder must exist '
			. '(files_mkdir creates it); outside your personal folder ask the user and retry with confirm_shared.';
	}

	/** @return string description of files_upload_base64, read by the model and therefore fixed English */
	public static function uploadBase64Tool(): string {
		return 'Create a NEW file of any type (docx, xlsx, pdf, image, zip) from its base64-encoded content passed inline, '
			. 'binary-stable without the bytes passing through the model as text: every MCP client can send it, no '
			. 'client-side network access is needed. Without confirm: true it returns the plan; with confirm: true the '
			. 'file is written and the answer carries path, size, etag and fileId. The decoded content is checked '
			. 'against the upload limit before anything is written. Never overwrites a file with content: an existing '
			. 'name is refused, so use files_checkout to replace an existing file. For a small text file use '
			. 'files_create. The folder must exist (files_mkdir creates it); outside your personal folder ask the user '
			. 'and retry with confirm_shared.';
	}

	/** @return string description of the path of files_upload, files_create and files_upload_base64 */
	public static function newFilePath(): string {
		return 'Full path of the new file, including its name, e.g. /Reports/Report.docx';
	}

	/** @return string description of the size argument of files_upload */
	public static function uploadSize(): string {
		return 'Size of the local file in bytes, optional: a size over the upload limit is refused before any link is issued';
	}

	/** @return string description of the content argument of files_create */
	public static function createContent(): string {
		return 'Complete text of the new file, up to 1 MB of UTF-8';
	}

	/** @return string description of the content_base64 argument of files_upload_base64 and files_replace_base64 */
	public static function contentBase64(): string {
		return 'Complete content of the file as strict base64; the decoded size must not exceed the upload limit and invalid base64 is refused before anything is written';
	}

	/** @return string the plan of files_upload_base64 */
	public static function planUploadBase64(): string {
		return Translator::t('Nothing was changed. After your approval the new file below is created from the decoded base64 content.');
	}

	/** @return string a content_base64 argument that is not strict base64 */
	public static function base64Invalid(): string {
		return Translator::t('content_base64 is not valid base64; nothing was written.');
	}

	/**
	 * @param int $limit decoded-size limit in bytes
	 * @return string a base64 payload whose decoded size exceeds the limit
	 */
	public static function base64TooLarge(int $limit): string {
		return Translator::t('The decoded content exceeds the upload limit of %s bytes; nothing was written.', [(string)$limit]);
	}

	/** @return string the plan of files_upload */
	public static function planUpload(): string {
		return Translator::t('Nothing was changed. After your approval a single-use upload link is issued that creates this new file; the file only appears once the bytes are sent to it.');
	}

	/** @return string the plan of files_create */
	public static function planCreate(): string {
		return Translator::t('Nothing was changed. After your approval the new text file below is created.');
	}

	/** @return string the consequence of a new file, shared by files_upload and files_create */
	public static function planNewFileConsequence(): string {
		return Translator::t('Nothing is overwritten: if a file with this name already exists, with content, nothing is written.');
	}

	/** @return string the confirmed files_upload, telling the agent what to do with the link */
	public static function uploadIssued(): string {
		return Translator::t('Send the file with the curl command below before the link expires. The link works once: if the upload is refused before it is used, fix the request and send it again; otherwise call files_upload again.');
	}

	/**
	 * @param int $declared size files_upload declared for the file
	 * @return string an empty body for a link that expected bytes: the client failed to build the file
	 */
	public static function uploadEmptyDeclared(int $declared): string {
		return Translator::t('The uploaded body is empty, but files_upload declared %s bytes; nothing was written and the link still works.', [(string)$declared]);
	}

	/** @return string the create link of files_upload expired or was already used */
	public static function createTokenSpent(): string {
		return Translator::t('This upload link has expired or has already been used. Call files_upload again.');
	}

	/** @return string a new file whose name is already taken */
	public static function fileExists(): string {
		return Translator::t('A file with this name already exists; use files_checkout to replace it or choose another name.');
	}

	/**
	 * The server's native file locking is unavailable or the storage backend does not support it, so exclusive
	 * new-file creation is refused fail-closed before touching storage.
	 *
	 * @return string refusal explaining that server file locking is required
	 */
	public static function lockingUnavailable(): string {
		return Translator::t('Creating a new file needs the file locking of the server, which is unavailable here; nothing was changed. An administrator can enable file locking.');
	}

	/**
	 * The folder of a new file is missing or hidden. Both answer the same, starting with the generic not-found,
	 * so a hidden folder cannot be told apart from one that does not exist.
	 *
	 * @return string the refusal, with the way out for a folder that really is missing
	 */
	public static function createFolderMissing(): string {
		return CommonMessages::notFound() . ' ' . Translator::t('If the destination folder does not exist yet, create it first with files_mkdir.');
	}

	/**
	 * @param int $limit maximum accepted size in bytes
	 * @return string inline content over the files_create limit
	 */
	public static function createTooLarge(int $limit): string {
		return Translator::t('Content exceeds the limit of %s bytes for files_create; use files_upload for a larger file.', [(string)$limit]);
	}

	/** @return string the write of a new file failed after the empty file may have appeared */
	public static function createFailed(): string {
		return Translator::t('Failed to write file; an empty file with this name may have been left in place.');
	}

	/** @return string A completed new-file write whose current state could not be confirmed, without a backup claim. */
	public static function writeUnconfirmed(): string {
		return Translator::t('The file was written, but its current state could not be confirmed. Check Files before trying again; nothing was retried or rolled back.');
	}

	/**
	 * @param string|null $reason the refusal that stopped the content write (quota, lock), null for an unexplained failure
	 * @param string $path the path of the new file as the actor sees it
	 * @return string the reason, then the file the failed write left behind and what the next attempt has to do
	 */
	public static function createLeftBehind(?string $reason, string $path): string {
		$left = Translator::t('The content of the new file could not be written completely: an empty or incomplete file was left at %s. Use another name or replace that file on the next attempt.', [$path]);
		return $reason === null ? $left : $reason . ' ' . $left;
	}

	/**
	 * @param string|null $reason the refusal the creation answered, null for an unexplained failure
	 * @param string $path the path of the new file as the actor sees it
	 * @return string the reason, then that a file now exists at that path, of this write or of another client
	 */
	public static function createMayExist(?string $reason, string $path): string {
		$may = Translator::t('The new file could not be confirmed: a file now exists at %s, created by this write or by another client. Check it before trying again; nothing was deleted.', [$path]);
		return $reason === null ? $may : $reason . ' ' . $may;
	}

	/**
	 * @param string|null $reason the refusal the creation answered, null for an unexplained failure
	 * @return string the reason, then that a file may have been created, without naming it
	 */
	public static function createUnconfirmed(?string $reason): string {
		$may = Translator::t('The new file could not be confirmed and a file may have been created. Check Files before trying again; nothing was deleted.');
		return $reason === null ? $may : $reason . ' ' . $may;
	}

	/** @return string the rule of a path that names no file Nextcloud accepts */
	public static function newFileNameRule(): string {
		return Translator::t('must end in a file name Nextcloud accepts: no reserved name, forbidden character or extension, at most 250 bytes');
	}

	/** @return string the rule of a path whose extension files_create does not write */
	public static function createExtensionRule(): string {
		return Translator::t('files_create only writes text files (%s); use files_upload for any other type', [implode(', ', array_map(
			static fn (string $extension): string => '.' . $extension, \OCA\Mcp\Modules\Files\Creation\FileCreation::TEXT_EXTENSIONS))]);
	}
}
