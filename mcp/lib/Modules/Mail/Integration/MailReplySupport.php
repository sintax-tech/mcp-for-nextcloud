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
 *   interface passes) on the outgoing LocalMessage as inReplyToMessageId; OutboxService::saveMessage() stores the
 *   message with the recipients and attachments it is given, and OutboxService::sendMessage() runs the send chain;
 * - inReplyToMessageId only threads: it chooses no recipient, quotes nothing and copies no attachment;
 *   MailTransmission::sendMessage() sets In-Reply-To and References to exactly that Message-ID, the parent only, never
 *   a chain of earlier ancestors. The legacy draft save (MailTransmission::saveDraft() with NewMessageData) has no reply;
 * - the Reply-To of a received message is read from its IMAP envelope (IMAPMessage::getReplyTo()); the cached
 *   Db\Message has none;
 * - after the message was sent and copied, FlagRepliedMessageHandler adds \Answered to the copies that
 *   MessageMapper::findByMessageId() returns from the account's cached messages with that Message-ID, in any folder,
 *   except where its own tests skip one: `getMyAcls() !== null && !strpos(getMyAcls(), 'w')` (which also skips an ACL
 *   that starts with `w`) and the Sent and Drafts special uses. A reply can therefore mark copies in folders the reply
 *   never named, and the Mail app does not say which. This is the Mail app's own behaviour, never worked around here: a
 *   plan can only warn that it may happen, never list those folders or count them.
 *
 * The check is lazy and has no effect: the installed version, then the classes and the public methods the reply path
 * calls, with their parameters, looked up by reflection without building, saving or sending anything.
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
	/** The calls of the reply path: class key, method, and the leading parameters it is called with, in order. */
	private const CALLS = [
		['outbox', 'saveMessage', ['account', 'message', 'to', 'cc', 'bcc', 'attachments']],
		['outbox', 'sendMessage', ['message', 'account']],
		['messages', 'findByMessageId', ['account', 'messageId']],
	];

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
	 * @return bool true from MINIMUM_VERSION on when the Mail classes, column and calls exist; false for an older,
	 *     unknown or unreadable version, or a Mail whose classes or calls are not there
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
	 * Whether the classes the reply path goes through are loaded with the column and the calls it relies on: each call a
	 * public instance method whose leading parameters are the ones it is called with, in order, and which needs no
	 * other argument. Only reflection is used: nothing is built, saved or sent. The names are parameters so that the
	 * check itself is proven against classes of the test; {@see available()} always passes the Mail ones.
	 *
	 * @param string $localMessage the outgoing message class, which must declare inReplyToMessageId
	 * @param string $outbox the Outbox service class, with saveMessage() and sendMessage()
	 * @param string $messages the cached message mapper class, with findByMessageId()
	 * @return bool true when all three exist with the column and every call
	 */
	public static function shapeOf(string $localMessage, string $outbox, string $messages): bool {
		if (!class_exists($localMessage) || !property_exists($localMessage, 'inReplyToMessageId')) {
			return false;
		}
		$classes = ['outbox' => $outbox, 'messages' => $messages];
		foreach (self::CALLS as [$class, $method, $parameters]) {
			if (!self::callable($classes[$class], $method, $parameters)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $class the class
	 * @param string $method the method called
	 * @param list<string> $parameters the names of the arguments it is called with, in order
	 * @return bool whether the class exists and the method is public, not static, starts with those parameters and
	 *     requires no other
	 */
	private static function callable(string $class, string $method, array $parameters): bool {
		if (!class_exists($class) || !method_exists($class, $method)) {
			return false;
		}
		$reflection = new \ReflectionMethod($class, $method);
		$names = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $reflection->getParameters());
		return $reflection->isPublic() && !$reflection->isStatic()
			&& array_slice($names, 0, count($parameters)) === $parameters
			&& $reflection->getNumberOfRequiredParameters() <= count($parameters);
	}
}
