<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;

/** Description, confirmation and refusal text for sending an existing draft. */
final class MailSendDraftMessages {
	public const TOOL = 'Send a synchronized draft from the account’s Drafts folder. Mail 6.0.1 also supports threaded reply drafts. Use the message ID from mail_list_messages, not an IMAP UID or a local draft ID. Requires mail.send and mail.read. Review the plan with the user and send only with confirm: true and the same plan_state. The draft moves through the native Outbox for immediate sending. If the outcome is uncertain, check Sent and the Mail Outbox before doing anything else.';

	/** @return string Generic refusal before staging. */
	public static function unavailable(): string {
		return Translator::t('This draft cannot be sent through MCP. Check the draft in Mail.');
	}

	/** @return string Original of a threaded draft is missing or outside scope. */
	public static function originalUnavailable(): string {
		return Translator::t('Mail could not find the original message of this reply draft within your access.');
	}

	/** @return string Plan note about transferring the draft. */
	public static function movesToOutbox(): string {
		return Translator::t('On confirmation, Mail moves this draft to the Outbox and attempts to send it immediately. Check the Outbox if sending fails.');
	}

	/** @return string Refusal when a confirmation cannot hold an exclusive lock. */
	public static function busy(): string {
		return Translator::t('The draft cannot be locked for sending. Nothing was sent.');
	}

	/** @return string Refusal when an attachment copy was not verified. */
	public static function attachmentFailed(): string {
		return Translator::t('Mail could not prepare the draft attachments. Nothing was sent.');
	}

	/** @return string Refusal when the native transition could not be verified. */
	public static function outboxUnverified(): string {
		return Translator::t('No send was requested. Check the draft and the Mail Outbox before trying again.');
	}

	/** Static text only. */
	private function __construct() {}
}
