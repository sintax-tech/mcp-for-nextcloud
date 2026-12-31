<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Presentation;

use OCA\Mcp\L10n\Translator;

/** Description, parameter texts, plan wording, refusals and outcomes of notifications_send. */
final class SendingMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of notifications_send */
	public static function tool(): string {
		return 'Sends one native Nextcloud notification to the authenticated user only. It appears in their notification list. '
			. 'Push delivery depends on the device and Nextcloud push settings. '
			. 'Dismissing it from the list later cannot recall what was already delivered. '
			. 'There is no recipient parameter and no way to reach another account. '
			. 'subject is one line of plain text; message is optional plain text; link is optional and must be a URL of this '
			. 'Nextcloud instance. HTML and control characters are refused. The notification is shown as coming from MCP for Cloud. '
			. 'Sending normally requires confirm:true after approval. An administrator policy may allow immediate sending. '
			. 'Pass confirm:false to preview without sending. The receipt is read back from the '
			. 'Notifications app, and an uncertain result is reported and never retried. Requires the opt-in notifications.send '
			. 'grant and an enabled Notifications app with a compatible native API.';
	}

	/** @return string description of subject */
	public static function subject(): string {
		return 'One line of plain text shown as the notification title (at most 255 characters).';
	}

	/** @return string description of message */
	public static function message(): string {
		return 'Optional plain-text body (at most 4000 characters; line breaks allowed).';
	}

	/** @return string description of link */
	public static function link(): string {
		return 'Optional URL of this Nextcloud instance opened when the notification is clicked: absolute, or a path that '
			. 'starts with "/". Links to other sites are refused.';
	}

	/**
	 * @param int $max longest subject, in characters
	 * @return string refusal of an empty, multi-line or too long subject
	 */
	public static function badSubject(int $max): string {
		return Translator::t('Provide a subject of one line with 1 to %s characters.', [(string)$max]);
	}

	/**
	 * @param int $max longest message, in characters
	 * @return string refusal of a too long message
	 */
	public static function badMessage(int $max): string {
		return Translator::t('The message can have at most %s characters.', [(string)$max]);
	}

	/** @return string refusal of HTML or control characters */
	public static function notPlainText(): string {
		return Translator::t('The notification text must be plain text, without HTML or control characters.');
	}

	/** @return string refusal of a link outside the instance */
	public static function foreignLink(): string {
		return Translator::t('The link must be a URL of this Nextcloud instance.');
	}

	/** @return string refusal when the Notifications app cannot be used */
	public static function unavailable(): string {
		return Translator::t('Sending notifications requires an enabled Notifications app with a compatible native API.');
	}

	/** @return string refusal of an impersonated session */
	public static function impersonating(): string {
		return Translator::t('Sending a notification while impersonating another account is not allowed.');
	}

	/** @return string refusal when the signed-in account differs from the actor */
	public static function otherAccount(): string {
		return Translator::t('The signed-in account does not match the account that would receive this notification.');
	}

	/** @return string refusal without the grant */
	public static function notGranted(): string {
		return Translator::t('You cannot send notifications.');
	}

	/** @return string plan sentence */
	public static function planMessage(): string {
		return Translator::t('One notification will be sent to you only, shown as coming from MCP for Cloud.');
	}

	/** @return string plan warning */
	public static function planWarning(): string {
		return Translator::t('Dismissing this notification from your list later cannot recall what was already delivered. Push delivery depends on the device and Nextcloud push settings.');
	}

	/** @return string receipt of a sent notification */
	public static function sent(): string {
		return Translator::t('The notification was sent. A later read shows it in your notifications.');
	}

	/** @return string receipt when the result cannot be confirmed */
	public static function uncertain(): string {
		return Translator::t('The notification may have been sent, but the result is uncertain. It was not tried again.');
	}

	/** @return string receipt when the read-back shows nothing was stored */
	public static function notSent(): string {
		return Translator::t('The notification was not sent. Nothing was stored.');
	}
}
