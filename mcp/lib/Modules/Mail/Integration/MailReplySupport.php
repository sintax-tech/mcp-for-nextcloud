<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCP\App\IAppManager;

/**
 * Whether the installed Mail app answers an email in its thread the way mail-reply-path.json records it from the
 * SHA256-pinned releases (MailReplyPathContractTest ties MINIMUM_VERSION to that record):
 *
 * - OutboxController::create() puts the `messageId` of the message answered (Db\Message::getMessageId(), what the Mail
 *   interface passes) on the outgoing LocalMessage as inReplyToMessageId, and OutboxService::saveMessage() stores it;
 * - MailTransmission::sendMessage() sets In-Reply-To and References to exactly that Message-ID: the parent only, never
 *   a chain of earlier ancestors;
 * - after the message was sent and copied, FlagRepliedMessageHandler adds \Answered to every other copy with that
 *   Message-ID in the whole account, whatever folder it is in, except read-only folders, Sent and Drafts. A reply can
 *   therefore mark copies in folders the reply never named, and the Mail app does not say which: a plan can only warn
 *   that this may happen, never list those folders or count them.
 *
 * The check is lazy and has no effect: the installed version and the presence of the classes, column and method the
 * contract names, without building, saving or sending anything.
 */
final class MailReplySupport {
	/** First pinned Mail release whose reply path is the recorded one; every later pinned release keeps it. */
	public const MINIMUM_VERSION = '5.0.0';
	/** OCA\Mail\Db\LocalMessage: the outgoing message, with its inReplyToMessageId column. */
	private const LOCAL_MESSAGE_CLASS = 'OCA\\Mail\\Db\\LocalMessage';
	/** OCA\Mail\Service\OutboxService: saves and sends the outgoing message. */
	private const OUTBOX_SERVICE_CLASS = 'OCA\\Mail\\Service\\OutboxService';
	/** OCA\Mail\Db\MessageMapper: findByMessageId(), the lookup of the copies the replied flag reaches. */
	private const MESSAGE_MAPPER_CLASS = 'OCA\\Mail\\Db\\MessageMapper';

	/**
	 * Constructor of a class with static members only.
	 *
	 * @return void
	 */
	private function __construct() {
	}

	/**
	 * Whether the installed Mail app is a release with the recorded reply path.
	 *
	 * @param IAppManager $apps the server's app manager
	 * @return bool true from MINIMUM_VERSION on when the Mail classes, column and method exist; false for an older,
	 *     unknown or unreadable version, or a Mail whose classes are not there
	 */
	public static function available(IAppManager $apps): bool {
		return self::versionSupported((string)$apps->getAppVersion(MailServices::APP_ID))
			&& self::shapeOf(self::LOCAL_MESSAGE_CLASS, self::OUTBOX_SERVICE_CLASS, self::MESSAGE_MAPPER_CLASS);
	}

	/**
	 * @param string $version the installed Mail version
	 * @return bool true for a readable version from MINIMUM_VERSION on; false for an older, empty or unreadable one
	 */
	public static function versionSupported(string $version): bool {
		return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?$/D', $version) === 1 && version_compare($version, self::MINIMUM_VERSION, '>=');
	}

	/**
	 * Whether the classes the reply path goes through are loaded with the column and the method it relies on. Only
	 * class names are looked up: nothing is built, saved or sent. The names are parameters so that the check itself is
	 * proven against classes of the test; {@see available()} always passes the Mail ones.
	 *
	 * @param string $localMessage the outgoing message class, which must declare inReplyToMessageId
	 * @param string $outbox the Outbox service class
	 * @param string $messages the cached message mapper class, which must have findByMessageId()
	 * @return bool true when all three exist with the column and the method
	 */
	public static function shapeOf(string $localMessage, string $outbox, string $messages): bool {
		return class_exists($localMessage) && property_exists($localMessage, 'inReplyToMessageId')
			&& class_exists($outbox)
			&& class_exists($messages) && method_exists($messages, 'findByMessageId');
	}
}
