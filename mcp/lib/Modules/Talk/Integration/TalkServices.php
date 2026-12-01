<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Integration;
use OCA\Mcp\Modules\Talk\{Failures\TalkUnavailableException};
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/**
 * Names the optional Nextcloud Talk classes, so the module compiles and the suite passes with the spreed app
 * absent. Native Talk class names stay in this Integration directory. Handlers receive plain objects and are
 * tested with doubles.
 */
class TalkServices {
	public const APP_ID = 'spreed';

	private const MANAGER_CLASS = 'OCA\\Talk\\Manager';
	private const CHAT_MANAGER_CLASS = 'OCA\\Talk\\Chat\\ChatManager';
	private const PARTICIPANT_SERVICE_CLASS = 'OCA\\Talk\\Service\\ParticipantService';
	private const ROOM_SERVICE_CLASS = 'OCA\\Talk\\Service\\RoomService';
	private const ATTENDEE_CLASS = 'OCA\\Talk\\Model\\Attendee';
	private const ROOM_CLASS = 'OCA\\Talk\\Room';
	private const WEBINARY_CLASS = 'OCA\\Talk\\Webinary';
	private const FILES_UTIL_CLASS = 'OCA\\Talk\\Files\\Util';
	private const CONFIG_CLASS = 'OCA\\Talk\\Config';

	/**
	 * @param IAppManager $appManager app enablement, checked per user on every call
	 * @param ContainerInterface $container resolves the Talk services lazily by class name
	 * @param IUserManager|null $userManager resolves the UID to the IUser that IAppManager::isEnabledForUser() expects
	 */
	public function __construct(
		private IAppManager $appManager,
		private ContainerInterface $container,
		private ?IUserManager $userManager = null,
	) {}

	/**
	 * Whether the optional spreed app is enabled for the user on this very call.
	 * @param string $userId authenticated caller
	 * @return bool whether the supported Talk app is enabled for the caller
	 */
	public function isEnabledFor(string $userId): bool {
		// isEnabledForUser() takes an IUser, never the UID string: passing the string breaks at runtime.
		$user = $this->userManager?->get($userId);
		if ($this->userManager !== null && $user === null) {
			return false;
		}
		// A Talk older than MCP supports (AppEnablement::MINIMUM_VERSIONS) counts as off.
		return AppEnablement::forUser($this->appManager, self::APP_ID, $user);
	}

	/**
	 * OCA\Talk\Manager: rooms for a user and room resolution by token.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Manager
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function manager(string $userId): object {
		return $this->resolve(self::MANAGER_CLASS, $userId);
	}

	/**
	 * OCA\Talk\Chat\ChatManager: chat history, parent comment and message sending.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Chat\ChatManager
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function chatManager(string $userId): object {
		return $this->resolve(self::CHAT_MANAGER_CLASS, $userId);
	}

	/**
	 * OCA\Talk\Service\ParticipantService: participant lookup and permissions.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Service\ParticipantService
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function participantService(string $userId): object {
		return $this->resolve(self::PARTICIPANT_SERVICE_CLASS, $userId);
	}

	/**
	 * OCA\Talk\Service\RoomService: creation of conversations, the one path the product itself uses for it.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Service\RoomService
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function roomService(string $userId): object {
		return $this->resolve(self::ROOM_SERVICE_CLASS, $userId);
	}

	/**
	 * Talk constants the permission checks depend on, read from the loaded classes instead of being copied here,
	 * so a change of value upstream cannot silently loosen or break the ACL.
	 *
	 * @param string $userId authenticated caller
	 * @return array{chatPermission:int, lobbyIgnorePermission:int, readOnly:int, changelogType:int, lobbyNone:int, actorUsers:string, groupType:int}
	 * @throws TalkUnavailableException When spreed is disabled for the user or a class is not loaded
	 */
	public function conversationConstants(string $userId): array {
		if (!$this->isEnabledFor($userId)) {
			throw new TalkUnavailableException();
		}
		foreach ([self::ATTENDEE_CLASS, self::ROOM_CLASS, self::WEBINARY_CLASS] as $class) {
			if (!class_exists($class)) {
				throw new TalkUnavailableException();
			}
		}

		return [
			'chatPermission' => (int)constant(self::ATTENDEE_CLASS . '::PERMISSIONS_CHAT'),
			'lobbyIgnorePermission' => (int)constant(self::ATTENDEE_CLASS . '::PERMISSIONS_LOBBY_IGNORE'),
			'readOnly' => (int)constant(self::ROOM_CLASS . '::READ_ONLY'),
			'changelogType' => (int)constant(self::ROOM_CLASS . '::TYPE_CHANGELOG'),
			'lobbyNone' => (int)constant(self::WEBINARY_CLASS . '::LOBBY_NONE'),
			'actorUsers' => (string)constant(self::ATTENDEE_CLASS . '::ACTOR_USERS'),
			'groupType' => (int)constant(self::ROOM_CLASS . '::TYPE_GROUP'),
		];
	}

	/**
	 * Talk's special read markers, read from the loaded chat manager class like the other constants.
	 *
	 * @param string $userId authenticated caller
	 * @return array{unreadMigration:int, unreadFirstMessage:int}
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function unreadMarkers(string $userId): array {
		if (!$this->isEnabledFor($userId) || !class_exists(self::CHAT_MANAGER_CLASS)) {
			throw new TalkUnavailableException();
		}
		return [
			'unreadMigration' => (int)constant(self::CHAT_MANAGER_CLASS . '::UNREAD_MIGRATION'),
			'unreadFirstMessage' => (int)constant(self::CHAT_MANAGER_CLASS . '::UNREAD_FIRST_MESSAGE'),
		];
	}

	/**
	 * The object type Talk binds the room of a file to (`Room::OBJECT_TYPE_FILE`, 'file' in Talk 24.0.6 and 25.0.6,
	 * tests/fixtures/nextcloud-api/talk-file-rooms.json), read from the loaded class like the other constants.
	 *
	 * @param string $userId authenticated caller
	 * @return string the object type of file rooms
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function fileObjectType(string $userId): string {
		if (!$this->isEnabledFor($userId) || !class_exists(self::ROOM_CLASS)) {
			throw new TalkUnavailableException();
		}
		return (string)constant(self::ROOM_CLASS . '::OBJECT_TYPE_FILE');
	}

	/**
	 * OCA\Talk\Files\Util: the file checks Talk's own Files route applies before it creates the room of a file.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Files\Util
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function filesUtil(string $userId): object {
		return $this->resolve(self::FILES_UTIL_CLASS, $userId);
	}

	/**
	 * OCA\Talk\Config: Talk's settings, among them whether public rooms need a password.
	 *
	 * @param string $userId authenticated caller
	 * @return object OCA\Talk\Config
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function talkConfig(string $userId): object {
		return $this->resolve(self::CONFIG_CLASS, $userId);
	}

	/**
	 * The type of the room Talk creates for a file (`Room::TYPE_PUBLIC`, 3 in Talk 24.0.6 and 25.0.6), read from the
	 * loaded class like the other constants.
	 *
	 * @param string $userId authenticated caller
	 * @return int the public room type
	 * @throws TalkUnavailableException When spreed is disabled for the user or the class is not loaded
	 */
	public function publicRoomType(string $userId): int {
		if (!$this->isEnabledFor($userId) || !class_exists(self::ROOM_CLASS)) {
			throw new TalkUnavailableException();
		}
		return (int)constant(self::ROOM_CLASS . '::TYPE_PUBLIC');
	}

	/**
	 * Resolves a Talk class by name only after the app is confirmed enabled and the class exists.
	 *
	 * @param string $class Fully qualified Talk class name, never a hard reference from the module
	 * @param string $userId Authenticated user, because app enablement is per user
	 * @return object The Talk service, untyped on purpose: the class may not exist in this installation
	 * @throws TalkUnavailableException When spreed is disabled, the class is absent or the container returns no object
	 */
	protected function resolve(string $class, string $userId): object {
		if (!$this->isEnabledFor($userId) || !class_exists($class)) {
			throw new TalkUnavailableException();
		}
		$service = $this->container->get($class);
		if (!is_object($service)) {
			throw new TalkUnavailableException();
		}
		return $service;
	}
}
