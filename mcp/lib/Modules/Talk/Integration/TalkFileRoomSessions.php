<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\FileRoomUncertainException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Presentation\FileJoinMessages;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use OCP\IUserManager;
use Throwable;

/**
 * Talk's own way into the room of a file (TALK-FILE-ROOMS.md, Talk 24.0.6 and 25.0.6): the room by its object, the
 * actor's participation, ParticipantService::joinRoom(), whose Files listener adds the persistent participant, and
 * leaveRoomAsSession() for the session the join opened. Nothing here adds a participant directly.
 */
final class TalkFileRoomSessions {
	/** What getRoomByObject() throws when no room is bound to the object. */
	private const ROOM_NOT_FOUND = 'OCA\\Talk\\Exceptions\\RoomNotFoundException';

	/** What getParticipant() throws for an account that takes no part in the room. */
	private const PARTICIPANT_NOT_FOUND = 'OCA\\Talk\\Exceptions\\ParticipantNotFoundException';

	/** What joinRoom() throws when the Files listener cancels the join, before anything is added. */
	private const UNAUTHORIZED = 'OCA\\Talk\\Exceptions\\UnauthorizedException';

	/**
	 * @param TalkServices $talkServices lazy native Talk services and constants
	 * @param IUserManager $users the account joinRoom() takes
	 */
	public function __construct(private TalkServices $talkServices, private IUserManager $users) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param int $fileId native file id
	 * @return object|null the oldest room bound to the file, or null when there is none
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When Talk fails otherwise: an unknown answer is never taken as "no room"
	 */
	public function room(string $userId, int $fileId): ?object {
		$objectType = $this->talkServices->fileObjectType($userId);
		try {
			return $this->talkServices->manager($userId)->getRoomByObject($objectType, (string)$fileId);
		} catch (Throwable $e) {
			if (is_a($e, self::ROOM_NOT_FOUND)) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * @param string $userId authenticated actor
	 * @param object $room native room
	 * @return bool whether the actor is an attendee of the room
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When Talk fails otherwise: an unknown answer is never taken as "not a participant"
	 */
	public function participates(string $userId, object $room): bool {
		try {
			$this->talkServices->participantService($userId)->getParticipant($room, $userId, false);
			return true;
		} catch (Throwable $e) {
			if (is_a($e, self::PARTICIPANT_NOT_FOUND)) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * The actor's participation as the database holds it now. getParticipant() with a false session id answers from
	 * Talk's actor cache (ParticipantService in Talk 24.0.6 and 25.0.6), which a join or leave listener may have filled
	 * before a concurrent removal; getParticipantWithActiveSession() always queries talk_attendees, with a LEFT JOIN on
	 * the sessions, so it also finds an attendee without a session.
	 *
	 * @param string $userId authenticated actor
	 * @param object $room native room
	 * @return bool whether the actor is an attendee of the room now
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When the read fails: an unknown answer is never taken as a participation
	 */
	public function participatesNow(string $userId, object $room): bool {
		try {
			$this->talkServices->participantService($userId)->getParticipantWithActiveSession($room, $userId);
			return true;
		} catch (Throwable $e) {
			if (is_a($e, self::PARTICIPANT_NOT_FOUND)) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Joins the room as the Files sidebar does: no password, the Files listener deciding and adding the participant.
	 *
	 * @param string $userId authenticated actor
	 * @param object $room native room of the file
	 * @return object the participant of the session the join opened
	 * @throws TalkUnavailableException When spreed is unavailable, before anything is joined
	 * @throws ConversationAccessException When the account is gone, or the Files listener cancelled the join
	 * @throws FileRoomUncertainException When joinRoom() fails otherwise once called: the participant may exist
	 */
	public function join(string $userId, object $room): object {
		$user = $this->users->get($userId) ?? throw new ConversationAccessException(Messages::conversationNotFound());
		$participants = $this->talkServices->participantService($userId);
		$roomService = $this->talkServices->roomService($userId);
		try {
			return $participants->joinRoom($roomService, $room, $user, '', false);
		} catch (Throwable $e) {
			if (is_a($e, self::UNAUTHORIZED)) {
				throw new ConversationAccessException(FileJoinMessages::refusedByTalk(), $e);
			}
			throw new FileRoomUncertainException($e);
		}
	}

	/**
	 * @param string $userId authenticated actor
	 * @param object $room native room of the file
	 * @param object $participant the participant joinRoom() returned
	 * @return void the session the join opened is closed
	 * @throws Throwable When Talk could not close it
	 */
	public function leave(string $userId, object $room, object $participant): void {
		$this->talkServices->participantService($userId)->leaveRoomAsSession($room, $participant);
	}
}
