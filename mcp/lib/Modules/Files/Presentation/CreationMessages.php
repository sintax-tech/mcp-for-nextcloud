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
		return 'Create a NEW file of any type (docx, xlsx, pdf, image, zip), without passing its content through the model. '
			. 'Two ways to supply the bytes: pass the `file` object of an attachment in this conversation (declared in '
			. 'the tool _meta as an OpenAI file param; the server downloads the download_url itself and writes the file), '
			. 'or, from a client with a shell, omit `file`: without confirm: true the call returns the plan, with confirm: true '
			. 'it returns uploadUrl, a single-use link valid for 15 minutes and bound to you and this path, and you send the bytes with '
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

	/** @return string description of the path of files_upload and files_create */
	public static function newFilePath(): string {
		return 'Full path of the new file, including its name, e.g. /Reports/Report.docx';
	}

	/** @return string description of the size argument of files_upload */
	public static function uploadSize(): string {
		return 'Size of the file in bytes, optional: a size over the upload limit is refused before any link is issued or any download starts';
	}

	/** @return string description of the file argument of files_upload: the OpenAI file-param object of a chat attachment */
	public static function uploadFile(): string {
		return 'A file attached to this conversation, as the host fills it in for a field declared in the tool _meta '
			. 'openai/fileParams: an object with download_url and file_id (required) plus optional mime_type and file_name. '
			. 'With confirm: true the server downloads the download_url itself (HTTPS only, redirects refused, up to the '
			. 'upload limit) and writes the file. Omit file when you upload through the returned uploadUrl instead.';
	}

	/** @return string description of the download_url of the file argument of files_upload */
	public static function uploadFileDownloadUrl(): string {
		return 'Temporary HTTPS URL the host generated for the attached file; the server downloads it once, without following redirects';
	}

	/** @return string description of the file_id of the file argument of files_upload */
	public static function uploadFileId(): string {
		return 'The host file identifier of the attachment';
	}

	/** @return string description of the optional mime_type of the file argument of files_upload */
	public static function uploadFileMimeType(): string {
		return 'MIME type of the attached file, when the host reports one';
	}

	/** @return string description of the optional file_name of the file argument of files_upload */
	public static function uploadFileName(): string {
		return 'Original name of the attached file, when the host reports one';
	}

	/** @return string description of the content argument of files_create */
	public static function createContent(): string {
		return 'Complete text of the new file, up to 1 MB of UTF-8';
	}

	/** @return string the plan of files_upload */
	public static function planUpload(): string {
		return Translator::t('Nothing was changed. After your approval a single-use upload link is issued that creates this new file; the file only appears once the bytes are sent to it.');
	}

	/** @return string the plan of files_upload with a file object: the server will download and write it */
	public static function planImport(): string {
		return Translator::t('Nothing was changed. After your approval the server downloads the attached file itself and creates this new file from its bytes.');
	}

	/** @return string the download_url of a file object is not an acceptable source */
	public static function importSourceRefused(): string {
		return Translator::t('The file source is refused: only a plain HTTPS URL without credentials is accepted, and the server never follows redirects.');
	}

	/** @return string the download of a file object failed or answered something unusable */
	public static function importFailed(): string {
		return Translator::t('The attached file could not be downloaded. Nothing was written; ask the user to re-attach the file or use another name.');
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
