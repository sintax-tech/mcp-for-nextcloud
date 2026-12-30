<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;

/** User-facing tag behavior and safe failures, with no native exception details. */
final class MailTagMessages {
	/** Read-only account admission followed by the user-wide catalogue. */
	public const LIST_TOOL = 'List the existing Mail tags offered in this account. The tags belong to the authenticated user and are shared across all their accounts, as in the Mail app. Requires mail.read. Never creates tags.';
	/** Confirmed native mutation, with deliberately neutral IMAP wording. */
	public const SET_TOOL = 'Add and/or remove existing Mail tags on one message after a confirmed plan. Requires mail.tags and mail.read. Use tag ids from mail_list_tags; never creates tags. The Mail app links tags by Message-ID, so copies in other folders or accounts of this user, even outside the MCP selection, may also display them. Without Message-ID the request is refused. Only the selected message can receive IMAP keyword changes. Mail 6.0.1 requires permanent IMAP keywords in the folder and verifies them in the receipt. Mail 5 can apply tags in Nextcloud alone and does not verify IMAP keywords. Never retry an uncertain result automatically.';
	/** Behavioral guide notes, also used by translated guide contracts. */
	public const GUIDE_NOTES = ['Mail tags belong to the user and are shared across their accounts. mail_list_tags lists the catalogue offered in an admitted account; mail_search_messages accepts a tag id. Applying or removing existing tags with mail_set_tags requires mail.tags and mail.read and a confirmed plan. The Mail app links tags by Message-ID: copies in other folders or accounts, including outside the MCP selection, may display them too, without disclosing which or how many. Messages without Message-ID are refused. Only the selected message can receive IMAP keyword changes. Mail 6.0.1 requires permanent IMAP keywords in the folder and verifies them in the receipt. Mail 5 can apply tags in Nextcloud alone and does not verify IMAP keywords.'];

	/** @return string The native cross-copy limitation, shown before and after every change. */
	public static function copies(): string { return Translator::t('The Mail app associates tags with the Message-ID. Copies of this message in other folders or accounts of your user, including outside the MCP selection, may display these tags too; it does not say which ones or how many.'); }
	/** @return string Verified scope of the receipt, without an unproved server claim. */
	public static function local(): string { return Translator::t('Tags are applied in Nextcloud. The Mail app updates IMAP keywords only on the selected message when the server supports them; keyword visibility in other mail clients was not verified.'); }
	/** @return string Keyword behavior shown before confirmation. */
	public static function keywordPlan(): string { return Translator::t('Mail 6.0.1 requires permanent IMAP keywords in this folder and checks them on the selected message. Mail 5 can apply tags in Nextcloud alone.'); }
	/** @return string The server refused a writable selection before STORE. */
	public static function readOnly(): string { return Translator::t('The mail server opened this folder as read-only. No tags were changed.'); }
	/** @return string A native label is not an allowed IMAP keyword for a tag. */
	public static function invalidKeyword(): string { return Translator::t('A tag has an IMAP keyword with invalid characters. No tags were changed.'); }
	/** @return string The keyword is reserved for a message flag. */
	public static function reservedKeyword(): string { return Translator::t('A tag uses an IMAP keyword reserved for message flags. No tags were changed.'); }
	/** @return string Two tags designate the same IMAP keyword. */
	public static function duplicateKeyword(): string { return Translator::t('Two tags use the same IMAP keyword. No tags were changed.'); }
	/** @return string Native PERMANENTFLAGS lacks custom keyword support on the selected folder. */
	public static function localOnly(): string { return Translator::t('The Mail app reported no support for custom IMAP keywords in this folder. The tag change was verified only in Nextcloud; other email clients may not see it.'); }
	/** @return string The writable folder cannot persist IMAP keywords. */
	public static function keywordsUnavailable(): string { return Translator::t('This folder does not support permanent IMAP keywords. No tags were changed.'); }
	/** @return string The selected message and Mail cache both confirmed the change. */
	public static function keywordsVerified(): string { return Translator::t('The tag change was verified in Nextcloud and on the selected IMAP message.'); }
	/** @return string Missing native association anchor. */
	public static function missingId(): string { return Translator::t('This message has no Message-ID. Tags cannot be changed because the Mail app needs it to associate existing tags. Nothing was changed.'); }
	/** @return string Invalid or contradictory request. */
	public static function invalid(): string { return Translator::t('Pass at least one tag id in add or remove, at most 20 per list, without duplicates or a tag in both lists.'); }
	/** @return string A tag outside the actor catalogue is indistinguishable from a missing tag. */
	public static function notFound(): string { return Translator::t('One or more Mail tags were not found. Use existing tag ids from mail_list_tags.'); }
	/** @return string Failure before any native tag mutation. */
	public static function unavailable(): string { return Translator::t('The Mail tag change could not be started. Nothing was changed.'); }
	/** @return string Native failure after a single attempt, with possible partial effects. */
	public static function uncertain(): string { return Translator::t('The Mail tag change could not be fully verified. Some changes may have been applied. Check the Mail app before trying again; do not repeat this call automatically.'); }
	/** @return string New preview required after a concurrent change. */
	public static function changed(): string { return Translator::t('The message or its tags changed since the plan. Review this new plan before confirming.'); }
}
