<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications;

use OCA\Mcp\Modules\Notifications\Tools\DismissNotification;
use OCA\Mcp\Modules\Notifications\Tools\ListNotifications;
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;

/** Ordered notifications catalog; new tools append here. */
final class NotificationsToolCatalog {
	/** Own-notification read, the one-id dismiss, then the send to oneself. */
	public const TOOLS = [ListNotifications::class, DismissNotification::class, SendNotification::class];
	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'notifications_dismiss' => false,
		'notifications_send' => false,
	];

	/** Static catalog only. */
	private function __construct() {}
}
