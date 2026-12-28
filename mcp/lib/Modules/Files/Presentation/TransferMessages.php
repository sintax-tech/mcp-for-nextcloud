<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages of the tools that carry a file inside the call. */
final class TransferMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of files_upload_base64, read by the model and therefore fixed English */
	public static function uploadTool(): string {
		return 'Create a NEW small file of any type (docx, xlsx, pdf, image, zip) from base64 content sent in this call. Use it when '
			. 'you cannot run curl; for a file over the size limit use files_upload, and for plain text files_create. Without confirm: true '
			. 'it returns the plan with the size and detected type and writes nothing. An occupied name is refused, never overwritten. '
			. 'The folder must exist; outside your personal folder ask the user and retry with confirm_shared.';
	}

	/** @return string description of files_replace_base64, read by the model and therefore fixed English */
	public static function replaceTool(): string {
		return 'Replace the whole content of an EXISTING small file of any type with base64 content sent in this call. Use it when you '
			. 'cannot run curl; for a file over the size limit use files_checkout. Without confirm: true it returns the plan with the '
			. 'current etag, size and detected type and writes nothing; confirming requires that etag and plan_state. The file keeps its id, a native '
			. 'version and the Files pre-write copy. Outside your personal folder ask the user and retry with confirm_shared.';
	}

	/** @return string description of files_download, read by the model and therefore fixed English */
	public static function downloadTool(): string {
		return 'Return the exact bytes of one small file of any type (pdf, docx, xlsx, image, zip) as an embedded resource, base64 in '
			. '`blob`, with its size, etag, type and sha256. Read-only. To read the text of a document use files_read; for a file over '
			. 'the size limit use files_checkout.';
	}

	/** @return string description of the content_base64 parameter */
	public static function content(): string {
		return 'Complete file content in standard base64 (RFC 4648, with padding): no spaces, line breaks or data: prefix. '
			. 'The decoded size is limited by the administrator, 512 KiB by default';
	}

	/** @return string description of the path of files_replace_base64 */
	public static function existingPath(): string {
		return 'Full path of the existing file to replace, e.g. /Reports/Report.docx';
	}

	/** @return string description of the etag of files_replace_base64 */
	public static function etag(): string {
		return 'etag shown in the plan, required with confirm: true; a file changed since is refused';
	}

	/** @return string the refusal of content that is not strict base64 */
	public static function invalidBase64(): string {
		return Translator::t('The content is not valid base64: use the standard alphabet with padding, without spaces, line breaks or a data: prefix. Nothing was written.');
	}

	/**
	 * @param int $limit largest size accepted, in bytes
	 * @return string the refusal of content over the limit
	 */
	public static function tooLargeToReceive(int $limit): string {
		return Translator::t('The file is larger than the limit of %s for content sent in the call. Nothing was written. Use files_upload for a new file or files_checkout to replace one.', [PlanFormatting::bytes($limit)]);
	}

	/**
	 * @param int $size size of the file, in bytes
	 * @param int $limit largest size delivered, in bytes
	 * @return string the refusal of a file over the limit
	 */
	public static function tooLargeToSend(int $size, int $limit): string {
		$shown = [PlanFormatting::bytes($size), PlanFormatting::bytes($limit)];
		// A difference smaller than the rounding is shown in bytes.
		$shown = $shown[0] === $shown[1] ? [$size . ' B', $limit . ' B'] : $shown;
		return Translator::t('The file has %1$s and the limit for a download in the answer is %2$s. Use files_checkout to download it.', $shown);
	}

	/** @return string the refusal of a file that changed while it was read */
	public static function changedDuringRead(): string {
		return Translator::t('The file changed while it was read; nothing was returned. Try again.');
	}

	/** @return string the refusal of a file shared without download permission */
	public static function downloadNotAllowed(): string {
		return Translator::t('The person who shared this file does not allow downloading it.');
	}

	/** @return string the refusal of a confirmed replacement without the planned ETag */
	public static function etagRequired(): string {
		return Translator::t('Confirm the replacement with the ETag from its plan. Nothing was written.');
	}

	/** @return string the closing line of the creation plan */
	public static function planUpload(): string {
		return Translator::t('Nothing is written until you confirm. Confirm to create the new file with this content.');
	}

	/** @return string the closing line of the replacement plan */
	public static function planReplace(): string {
		return Translator::t('Nothing is written until you confirm. Confirm to write this content over the file.');
	}
}
