<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders the notifications notifications_send stores, in the recipient's language, as plain text only.
 *
 * Only notifications of the app mcp with the agent subject are prepared; any other one is left to its own notifier.
 * The title says the notification came from MCP for Cloud. Text that is no longer plain (a row changed outside the tool)
 * is never shown: the notification is refused as unknown instead.
 */
final class McpNotifier implements INotifier {
	/** App id of the notifications this notifier prepares. */
	public const APP = 'mcp';

	/** Subject (and message) key of a notification sent by the assistant. */
	public const SUBJECT = 'agent_message';

	/** Object type; the object id is unique per call. */
	public const OBJECT_TYPE = 'agent_message';

	/**
	 * @param IFactory $l10n translations in the recipient's language
	 * @param IURLGenerator $urls icon of the app
	 */
	public function __construct(private IFactory $l10n, private IURLGenerator $urls) {
	}

	/** @return string notifier id */
	public function getID(): string {
		return self::APP;
	}

	/** @return string the product name shown in the notification settings; a brand, never translated */
	public function getName(): string {
		return 'MCP for Cloud';
	}

	/**
	 * @param INotification $notification the stored notification
	 * @param string $languageCode language of the recipient
	 * @return INotification the same notification with plain parsed subject, message and the app icon
	 * @throws UnknownNotificationException when it is not one of ours, or its text is not plain any more
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== self::APP || $notification->getSubject() !== self::SUBJECT) {
			throw new UnknownNotificationException();
		}
		$subject = $notification->getSubjectParameters()['subject'] ?? null;
		$message = $notification->getMessage() === self::SUBJECT ? ($notification->getMessageParameters()['message'] ?? null) : null;
		if (!is_string($subject) || $subject === '' || mb_strlen($subject, 'UTF-8') > SendNotificationInput::SUBJECT_MAX
			|| !SendNotificationInput::isPlain($subject, false)
			|| ($message !== null && (!is_string($message) || mb_strlen($message, 'UTF-8') > SendNotificationInput::MESSAGE_MAX
				|| !SendNotificationInput::isPlain($message, true)))) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10n->get(self::APP, $languageCode);
		$notification->setParsedSubject($l->t('MCP for Cloud: %s', [$subject]));
		if (is_string($message) && $message !== '') {
			$notification->setParsedMessage($message);
		}
		$notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(self::APP, 'app-dark.svg')));
		return $notification;
	}
}
