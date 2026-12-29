<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCP\EventDispatcher\IEventDispatcher;

/**
 * Tells the Mail app that a flag changed on the server, the way its own MailManager::flagMessage() does right after the
 * IMAP STORE: by dispatching OCA\Mail\Events\MessageFlaggedEvent. The Mail app's MessageCacheUpdaterListener then writes
 * the flag into its message cache, so its views and these tools agree; its spam, ham and junk listeners act only on the
 * $junk and $notjunk keywords, which this tool never sets.
 *
 * The event takes the message's UID up to Mail 5.10.x and the cached message itself from Mail 5.11.0 on (third
 * constructor parameter `int $uid`, then `Message $message`), so the shape is read from the installed class and both are
 * built exactly as that release's flagMessage() builds them (mail-flag-event.json checks the two shapes).
 */
class MailFlagEvent {
	/** The two constructors on record, parameter types by name: of Mail 5.10.11, and of 5.11.0 and 5.12.5. */
	public const SHAPES = [
		['account' => 'OCA\\Mail\\Account', 'mailbox' => 'OCA\\Mail\\Db\\Mailbox', 'uid' => 'int', 'flag' => 'string', 'set' => 'bool'],
		['account' => 'OCA\\Mail\\Account', 'mailbox' => 'OCA\\Mail\\Db\\Mailbox', 'message' => 'OCA\\Mail\\Db\\Message', 'flag' => 'string', 'set' => 'bool'],
	];

	/**
	 * Receives Nextcloud's event dispatcher.
	 *
	 * @param IEventDispatcher $events event dispatcher
	 * @return void
	 */
	public function __construct(
		private IEventDispatcher $events,
	) {
	}

	/**
	 * Dispatches the Mail app's flag event for one changed flag.
	 *
	 * @param string $eventClass OCA\Mail\Events\MessageFlaggedEvent, resolved by name
	 * @param object $account OCA\Mail\Account
	 * @param object $mailbox OCA\Mail\Db\Mailbox
	 * @param object $message OCA\Mail\Db\Message, the cached message the flag changed on
	 * @param string $flag seen or flagged, as the Mail app names it
	 * @param bool $set the new state
	 * @return void
	 * @throws \ReflectionException when the class does not exist
	 */
	public function dispatch(string $eventClass, object $account, object $mailbox, object $message, string $flag, bool $set): void {
		$this->events->dispatchTyped(new $eventClass($account, $mailbox, self::takesUid($eventClass) ? (int)$message->getUid() : $message, $flag, $set));
	}

	/** @param string $eventClass the event class @return bool whether it can be built, and its constructor is exactly one of {@see self::SHAPES} */
	public static function fits(string $eventClass): bool {
		if (!class_exists($eventClass) || !method_exists($eventClass, '__construct') || !(new \ReflectionClass($eventClass))->isInstantiable()) {
			return false;
		}
		$shape = [];
		foreach ((new \ReflectionMethod($eventClass, '__construct'))->getParameters() as $parameter) {
			$shape[$parameter->getName()] = (string)$parameter->getType();
		}
		return in_array($shape, self::SHAPES, true);
	}

	/**
	 * Whether the installed event takes the UID (Mail up to 5.10.x) rather than the message.
	 *
	 * @param string $eventClass the event class
	 * @return bool true when its third constructor parameter is an int
	 * @throws \ReflectionException when the class does not exist
	 */
	public static function takesUid(string $eventClass): bool {
		$parameter = (new \ReflectionMethod($eventClass, '__construct'))->getParameters()[2] ?? null;
		$type = $parameter?->getType();
		return $type instanceof \ReflectionNamedType && $type->getName() === 'int';
	}
}
