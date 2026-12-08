<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use InvalidArgumentException;
use OCA\Mcp\L10n\Translator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;

/**
 * Renders the notifications this app sends under its own app id mcp: the stored subject and message are plain text,
 * so the parsed forms are the same text.
 */
final class McpNotifier implements INotifier {
	/** @return string the app id NotificationsSender sets on every notification */
	public function getID(): string {
		return NotificationsSender::APP;
	}

	/** @return string human-readable name of this notifier */
	public function getName(): string {
		return Translator::t('MCP for Cloud');
	}

	/**
	 * @param INotification $notification the stored notification
	 * @param string $languageCode language the receiver reads
	 * @return INotification the notification with its parsed subject and message
	 * @throws InvalidArgumentException for a notification of another app
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== NotificationsSender::APP) {
			throw new InvalidArgumentException('The given notification does not belong to this notifier.');
		}
		$notification->setParsedSubject($notification->getSubject());
		if ($notification->getMessage() !== '') {
			$notification->setParsedMessage($notification->getMessage());
		}
		return $notification;
	}
}
