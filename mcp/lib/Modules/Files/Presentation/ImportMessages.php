<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages of the chat attachment tools; none ever names the URL. */
final class ImportMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of files_import_attachment, read by the model and therefore fixed English */
	public static function importTool(): string {
		return 'Save a file the user attached in this chat (any type: pdf, docx, xlsx, image) as a NEW file in Nextcloud. '
			. 'Pass the attachment in `file` exactly as the client provides it (download_url and file_id; mime_type and file_name '
			. 'when known) and the full destination path. Requires files.import_url and files.create. Without confirm: true it '
			. 'returns the plan and downloads nothing; with confirm: true the server downloads the attachment once from an origin '
			. 'the administrator allowed, within the size limit, and creates the file. An occupied name is refused. '
			. 'Use files_replace_with_attachment to replace a file. The folder must exist; outside your personal '
			. 'folder ask the user and retry with confirm_shared. Never write the download link in your answer.';
	}

	/** @return string description of files_replace_with_attachment, read by the model and therefore fixed English */
	public static function replaceTool(): string {
		return 'Replace the content of an EXISTING file in Nextcloud with a file the user attached in this chat, any type. '
			. 'Pass the attachment in `file` exactly as the client provides it and the path of the file to replace; pass the '
			. 'etag from the plan when confirming, to refuse a file changed since. Requires files.import_url and files.edit. Without confirm: true it '
			. 'returns the plan and downloads nothing; with confirm: true the server downloads the attachment once from an origin '
			. 'the administrator allowed, within the size limit, and only then writes it over the file, keeping its id, a native '
			. 'version and the Files pre-write copy. A failed download leaves the file untouched. Outside your personal folder '
			. 'ask the user and retry with confirm_shared. Never write the download link in your answer.';
	}

	/** @return string description of the `file` argument, read by the model */
	public static function fileArgument(): string {
		return 'The chat attachment as the client provides it: download_url and file_id, plus mime_type and file_name when known. '
			. 'Never type or alter a URL yourself.';
	}

	/** @return string description of the download_url property */
	public static function downloadUrl(): string {
		return 'Temporary HTTPS download link of the attachment, from the client.';
	}

	/** @return string description of the file_id property */
	public static function fileId(): string {
		return 'Identifier of the attachment in the client.';
	}

	/** @return string description of the mime_type property */
	public static function mimeType(): string {
		return 'Media type the client declared, if any.';
	}

	/** @return string description of the file_name property */
	public static function fileName(): string {
		return 'Original file name the client declared, if any.';
	}

	/** @return string description of the path of files_replace_with_attachment */
	public static function existingPath(): string {
		return 'Full path of the existing file to replace, e.g. /Reports/Report.pdf';
	}

	/** @return string the refusal of a confirmed replacement without the planned ETag */
	public static function replacementEtagRequired(): string {
		return Translator::t('Confirm the attachment replacement with the ETag from its plan.');
	}

	/** @return string the refusal of a link that is not an HTTPS link of an allowed origin */
	public static function originRefused(): string {
		return Translator::t('This attachment cannot be downloaded: its link is not an HTTPS link of an origin the administrator allowed. Nothing was downloaded or written.');
	}

	/** @return string the refusal when the administrator or the server transport does not allow imports now */
	public static function unavailable(): string {
		return Translator::t('Saving chat attachments is not available on this server now. Nothing was downloaded or written.');
	}

	/** @return string the refusal of an origin whose addresses are not all public, or that does not resolve */
	public static function unreachable(): string {
		return Translator::t('The origin of the attachment could not be reached safely. Nothing was downloaded or written.');
	}

	/**
	 * @param int $limit the limit in bytes
	 * @return string the refusal of an attachment over the limit
	 */
	public static function tooLarge(int $limit): string {
		return Translator::t('The attachment is larger than the limit of %s set by the administrator. Nothing was written.', [PlanFormatting::bytes($limit)]);
	}

	/** @return string the refusal of a download that did not complete */
	public static function downloadFailed(): string {
		return Translator::t('The attachment could not be downloaded. Nothing was written. If its link expired, ask the user to attach the file again and plan again.');
	}

	/** @return string the refusal when the transfer times out */
	public static function downloadTimedOut(): string {
		return Translator::t('The attachment download timed out. Nothing was written.');
	}

	/** @return string the closing line of the import plan */
	public static function planImport(): string {
		return Translator::t('Nothing is downloaded until you confirm. Confirm to download the attachment once and create the file.');
	}

	/** @return string the closing line of the replacement plan */
	public static function planReplace(): string {
		return Translator::t('Nothing is downloaded until you confirm. Confirm to download the attachment once and write it over the file; a failed download leaves the file as it is.');
	}

	/** @return string the line of a plan whose attachment declared no media type */
	public static function unknownType(): string {
		return Translator::t('not declared');
	}
}
