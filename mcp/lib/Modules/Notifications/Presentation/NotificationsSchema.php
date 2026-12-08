<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Presentation;

use OCA\Mcp\Mcp\Tools\ToolDefinition;

/** Strict own-notification schema and explicit limits of the opaque projection. */
final class NotificationsSchema {
	/** Fixed coverage warning, never a count of hidden source objects. */
	public const LIMITED = 'Coverage is limited; this is not a complete notification inbox.';
	/** Shared model guidance; no claims of formatted bell parity or historical pagination. */
	public const NOTE = 'Lists the authenticated user\'s latest own notifications, newest ID first, without marking anything read or dismissing anything. Returns only id, app and datetime; every notification is opaque. Subjects, messages, object references, parameters, links, icons, tokens and actions are never exposed. No source-format projector is provided yet, so the friendly text of the notification bell is unavailable. limit defaults to 50 and may be increased explicitly up to 200. Reads the latest own notifications up to a fixed ceiling of 1000. Resource scopes are applied before returning at most limit items. partial is always true because this metadata view is limited; truncated means more notifications may remain after the requested cut or the fixed native ceiling. Native malformed rows may be omitted, so an empty result does not prove an empty inbox. There is no older-page cursor, delta cursor or stored watermark. getAfterId means newer IDs and is not used as historical pagination. No formatter, notifier, prepare, dismiss, markProcessed, push or read-marker maintenance is invoked. Requires the opt-in notifications.read grant and the compatible Notifications app.';
	/** One-id dismiss guidance. The list note stays true: listing still does not dismiss. */
	public const DISMISS = 'Dismisses one notification that belongs to the authenticated user. Nothing is removed until the same call returns with confirm set to true. The preview names only the id and, when the notification is in that user\'s inbox, the app and the datetime. A missing id and an id that belongs to somebody else are reported the same way. Impersonation is refused. The confirmed call follows the Notifications app dismiss endpoint: notifier callbacks, then the deletion of that user\'s row, then a device push, then a read-back. A partial or uncertain result is reported and is not retried. Subjects, messages, object references, parameters, links, icons, tokens and actions are never exposed. Requires the opt-in notifications.dismiss grant and the compatible Notifications app.';
	/** Send guidance: the recipient is always the session's own account. */
	public const SEND = 'Sends one native Nextcloud notification to the authenticated user\'s own account, the account this session acts for; another recipient is never accepted. subject is a short one-liner and is required, at most 255 characters; message is an optional longer body of at most 1000 characters and link an optional absolute http or https URL of at most 2048 characters that is opened when the notification is clicked. Without confirm set to true the call returns a plan and sends nothing. With confirm set to true the notification is created through the server-side notification manager (OCP Notification API) under the app id mcp, so it appears in the web UI, the mobile apps and, with notify_push installed, as a native push. The receipt reads the stored row back and reports its id; a failed or unverifiable send is reported and is not retried. Impersonation is refused. Requires the opt-in notifications.send grant and the compatible Notifications app.';
	/** Static schema only. */
	private function __construct() {}
	/** @return ToolDefinition bounded opt-in metadata read */
	public static function definition(): ToolDefinition {
		return new ToolDefinition('notifications_list', 'notifications', 'read', self::NOTE, [
			'type' => 'object', 'additionalProperties' => false,
			'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50]],
		], app: 'notifications', requires: ['notifications.native']);
	}

	/** @return ToolDefinition one-id dismiss; confirm stays optional and is injected for writes */
	public static function dismiss(): ToolDefinition {
		return new ToolDefinition('notifications_dismiss', 'notifications', 'dismiss', self::DISMISS, [
			'type' => 'object', 'additionalProperties' => false, 'required' => ['id'],
			'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]],
		], app: 'notifications', destructiveHint: true, requires: ['notifications.dismiss']);
	}

	/** @return ToolDefinition own-account send; confirm stays optional and is injected for writes */
	public static function send(): ToolDefinition {
		return new ToolDefinition('notifications_send', 'notifications', 'send', self::SEND, [
			'type' => 'object', 'additionalProperties' => false, 'required' => ['subject'],
			'properties' => [
				'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
				'message' => ['type' => 'string', 'maxLength' => 1000],
				'link' => ['type' => 'string', 'maxLength' => 2048],
			],
		], app: 'notifications', requires: ['notifications.send']);
	}
}
