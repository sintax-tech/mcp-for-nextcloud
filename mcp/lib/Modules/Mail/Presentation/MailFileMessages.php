<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;

/** Refusals and receipts for files copied into native Mail drafts. */
final class MailFileMessages {
	/** Model-facing description of the draft-only attachment feature. */
	public const DRAFT_NOTICE = ' Optional attachments lists Files paths to copy into this draft; requires Mail 5.12.5 or later, mail.attach_files and files.read. The plan shows each name, size and MIME type. Changed files require a new plan. Files originals are never changed. Send the saved draft through the Mail app; direct send and reply with Files attachments are unavailable.';
	/** Model-facing description of the unavailable direct SMTP path. */
	public const SEND_NOTICE = ' Non-empty attachments from Files are refused without sending. Attach the files to a draft with mail_create_draft and send that draft through the Mail app.';
	/** Static presentation only. */
	private function __construct() {}
	/** @return string Direct attachment delivery is unavailable in this release. */
	public static function draftOnly(): string {
		return Translator::t('Attachments from Files are available only in drafts. Attach the files to a draft and send it through the Mail app. Nothing was sent.');
	}
	/** @return string Attaching Files needs its own permission. */
	public static function denied(): string {
		return Translator::t('Attaching files needs the separate Mail attach files permission and Files read permission. Ask your administrator.');
	}
	/** @return string The installed native draft save would silently omit attachments. */
	public static function versionRequired(): string {
		return Translator::t('Draft attachments require Mail 5.12.5 or later. No draft was saved and nothing was sent.');
	}
	/** @return string Read-back setup failed before the native draft save. */
	public static function beforeSaveFailed(): string {
		return Translator::t('The Mail draft could not be checked before saving. No draft was saved and nothing was sent.');
	}
	/** @return string The draft is verified; only temporary copy cleanup remains uncertain. */
	public static function verifiedCleanupPending(): string {
		return Translator::t('The draft and its attachments were verified, but some temporary Mail attachment copies could not be removed. Nothing was sent. Check the Mail app; do not repeat this call.');
	}
	/** @return string Aggregate attachment memory and size refusal. */
	public static function tooLarge(): string {
		return Translator::t('The attachments exceed the available size or memory budget. No draft was saved.');
	}
	/** @return string Copy verification failed before the draft save. */
	public static function copyFailed(): string {
		return Translator::t('An attachment could not be copied and verified. No draft was saved and nothing was sent.');
	}
	/** @return string An incomplete native cleanup must not be hidden. */
	public static function cleanupFailed(): string {
		return Translator::t('Some temporary Mail attachment copies could not be removed. Check the Mail app before trying again.');
	}
	/** @return string A saved draft cannot yet be verified. */
	public static function uncertain(): string {
		return Translator::t('The draft may have been saved, but its attachments could not be verified. Nothing was sent. Check the draft and its attachments in the Mail app; do not repeat this call.');
	}
}
