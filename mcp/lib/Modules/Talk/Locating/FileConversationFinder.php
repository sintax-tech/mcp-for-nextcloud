<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Tools\Reply;
use Throwable;

/**
 * Finds the existing Talk room of a file without creating, joining or reading anything that changes state.
 *
 * Talk's own GET /file/{fileId} creates the room when it is missing (TALK-FILE-ROOMS.md), so it is never used. The
 * lookup is `Manager::getRoomByObject()`, which only reads talk_rooms and grants nothing; the room then goes through
 * the same participant and lobby checks talk_read_messages applies, and must still be bound to that very file. A
 * file without a room, a room the actor does not take part in and a room the lobby bars are the same answer: no
 * conversation, and no token. Write access is reported only when talk_reply would let the actor post now: the grant,
 * Guests and app decision of the registry for that tool, then its native write checks.
 */
final class FileConversationFinder {
	/**
	 * @param TalkServices $talkServices lazy native Talk services and the file object type
	 * @param ConversationResolver $resolver the participant, lobby and write checks of the existing Talk tools
	 * @param ToolAccess $access the registry's decision on grant, Guests and app for talk_reply
	 */
	public function __construct(
		private TalkServices $talkServices,
		private ConversationResolver $resolver,
		private ToolAccess $access,
	) {
	}

	/**
	 * The conversation of a file the actor already reaches through Files.
	 *
	 * @param string $userId authenticated actor
	 * @param int $fileId native id of a file already admitted through Files
	 * @return FileConversation|null null when the file has no room the actor may read
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws PolicyUnavailable When the talk.reply grant cannot be read for a readable conversation
	 */
	public function find(string $userId, int $fileId): ?FileConversation {
		$objectType = $this->talkServices->fileObjectType($userId);
		try {
			$room = $this->talkServices->manager($userId)->getRoomByObject($objectType, (string)$fileId);
			$token = (string)$room->getToken();
		} catch (TalkUnavailableException $e) {
			throw $e;
		} catch (Throwable) {
			return null; // RoomNotFoundException, or a room Talk cannot load: no conversation either way
		}
		$conversation = $this->readable($userId, $token);
		if ($conversation === null || !$this->boundTo($conversation, $objectType, $fileId)) {
			return null;
		}
		return new FileConversation($conversation, $this->writable($userId, $token));
	}

	/**
	 * Whether a conversation the actor reads is the room of that file, so a token is never answered for another one.
	 *
	 * @param Conversation $conversation conversation resolved for the actor
	 * @param string $objectType the object type of file rooms
	 * @param int $fileId native file id
	 * @return bool whether its objectType and objectId name the file
	 */
	public function boundTo(Conversation $conversation, string $objectType, int $fileId): bool {
		try {
			return (string)$conversation->room->getObjectType() === $objectType
				&& (string)$conversation->room->getObjectId() === (string)$fileId;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $token token of the file's room
	 * @return Conversation|null the room and participant when the actor may read it, as talk_read_messages decides
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	private function readable(string $userId, string $token): ?Conversation {
		try {
			return $this->resolver->resolveForReading($userId, $token);
		} catch (ConversationAccessException|InvalidArgumentException) {
			return null;
		}
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $token token of the file's room
	 * @return bool whether talk_reply would accept the conversation now: the registry admits the tool, then the native
	 *     write checks pass, decided without opening the lobby
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws PolicyUnavailable When the talk.reply grant cannot be read: unknown is never reported as writable
	 */
	private function writable(string $userId, string $token): bool {
		if (!$this->access->allowed(Reply::definition()->toArray(), $userId)) {
			return false;
		}
		try {
			$this->resolver->resolveForWriting($userId, $token);
			return true;
		} catch (ConversationAccessException|InvalidArgumentException) {
			return false;
		}
	}
}
