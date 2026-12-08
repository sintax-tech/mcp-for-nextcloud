<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Modules\Talk\Failures\FileRoomUncertainException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCP\IAppConfig;
use Throwable;

/**
 * Talk's own pieces of the conversation of a file, read the way its Files route reads them in Talk 24.0.6 and 25.0.6
 * (tests/Unit/Contract/TALK-FILE-ROOMS.md): the conversations_files switch, the file checks of Files\Util, the password
 * rule of public rooms, the lookup by object and the creation through RoomService. The route itself is never called,
 * because it creates the room on a read.
 */
final class TalkFileRooms {
	/** The switch Talk's admin settings write (default on): '1'/'0' in Talk 24.0.6, a lexicon boolean in 25.0.6. */
	private const SWITCH = 'conversations_files';

	/** What getRoomByObject() throws when no room is bound to the object. */
	private const ROOM_NOT_FOUND = 'OCA\\Talk\\Exceptions\\RoomNotFoundException';

	/**
	 * @param TalkServices $talkServices lazy native Talk services and constants
	 * @param IAppConfig $appConfig the conversations_files switch of spreed
	 */
	public function __construct(private TalkServices $talkServices, private IAppConfig $appConfig) {
	}

	/**
	 * @return bool whether Talk offers conversations on files on this server
	 * @throws TalkUnavailableException When the switch cannot be read: unknown is never taken as on
	 */
	public function enabled(): bool {
		try {
			return $this->appConfig->getValueBool(TalkServices::APP_ID, self::SWITCH, true);
		} catch (Throwable) {
			throw new TalkUnavailableException();
		}
	}

	/**
	 * The name of the file as Talk finds it: a regular file in the actor's own tree, by ownership or a direct share.
	 *
	 * @param string $userId authenticated actor
	 * @param int $fileId native file id
	 * @return string|null the file name, or null when Talk does not find such a file for the actor
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function fileName(string $userId, int $fileId): ?string {
		$node = $this->talkServices->filesUtil($userId)->getAnyNodeOfFileAccessibleByUser((string)$fileId, $userId);
		return $node === null ? null : (string)$node->getName();
	}

	/**
	 * Whether Talk considers the file shared: another account reaches it, or a public link does. Only the decision
	 * leaves this method, never who has access.
	 *
	 * @param string $userId authenticated actor
	 * @param int $fileId native file id
	 * @return bool whether the route would open a conversation for it
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function shared(string $userId, int $fileId): bool {
		$util = $this->talkServices->filesUtil($userId);
		return count($util->getUsersWithAccessFile((string)$fileId, $userId)) > 1 || $util->canGuestsAccessFile((string)$fileId) === true;
	}

	/**
	 * @param string $userId authenticated actor
	 * @return bool whether Talk refuses a public room without password, which the room of a file is
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function passwordsEnforced(string $userId): bool {
		return $this->talkServices->talkConfig($userId)->isPasswordEnforced() === true;
	}

	/**
	 * The room Talk binds to the file, by the read-only lookup.
	 *
	 * @param string $userId authenticated actor
	 * @param int $fileId native file id
	 * @return string|null the token of the oldest room of the file, or null when there is none
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When Talk fails otherwise: an unknown answer is never taken as "no room"
	 */
	public function existing(string $userId, int $fileId): ?string {
		$objectType = $this->talkServices->fileObjectType($userId);
		try {
			return (string)$this->talkServices->manager($userId)->getRoomByObject($objectType, (string)$fileId)->getToken();
		} catch (Throwable $e) {
			if (is_a($e, self::ROOM_NOT_FOUND)) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * Creates the room of the file the way the route does: public, under the name Talk gives the file's room, without
	 * owner, bound to the file.
	 *
	 * @param string $userId authenticated actor, the actor of Talk's "conversation created" message
	 * @param int $fileId native file id
	 * @param string $roomName the name roomName() gave the room
	 * @return string the token of the new room
	 * @throws TalkUnavailableException When spreed is unavailable, before anything is created
	 * @throws FileRoomUncertainException When createConversation() fails once called: the room may exist
	 */
	public function create(string $userId, int $fileId, string $roomName): string {
		$type = $this->talkServices->publicRoomType($userId);
		$objectType = $this->talkServices->fileObjectType($userId);
		$roomService = $this->talkServices->roomService($userId);
		try {
			return (string)$roomService->createConversation($type, $roomName, null, $objectType, (string)$fileId)->getToken();
		} catch (Throwable $e) {
			throw new FileRoomUncertainException($e);
		}
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $fileName file name
	 * @return string the name Talk gives the room of that file (RoomService::prepareConversationName)
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function roomName(string $userId, string $fileName): string {
		return (string)$this->talkServices->roomService($userId)->prepareConversationName($fileName);
	}
}
