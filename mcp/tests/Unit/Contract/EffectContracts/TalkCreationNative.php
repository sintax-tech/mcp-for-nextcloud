<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCP\IUser;

/** Native RoomService and ParticipantService calls, recording room and invitation effects without MCP logic. */
final class TalkCreationNative {
	/** @var list<array<string, mixed>> created rooms */
	public array $created = [];
	/** @var list<array<string, mixed>> native participant additions */
	public array $invited = [];
	/** @var list<array{room:string, user:string, password:string, passed:bool}> joinRoom() calls that added alice to a file room */
	public array $joined = [];
	/** @var list<string> rooms whose join session was left */
	public array $left = [];

	/** @param TalkChat $chat rooms and messages */
	public function __construct(private TalkChat $chat) {
	}

	/**
	 * @param IUser $actor sender
	 * @param IUser $target recipient
	 * @return TalkFakeRoom stable direct room
	 */
	public function createOneToOneConversation(IUser $actor, IUser $target): TalkFakeRoom {
		$token = 'direct01';
		if (!isset($this->chat->rooms[$token])) {
			$this->chat->rooms[$token] = new TalkFakeRoom($token, $target->getDisplayName());
			$this->created[] = ['kind' => 'direct', 'owner' => $actor->getUID(), 'target' => $target->getUID(), 'token' => $token];
		}
		return $this->chat->rooms[$token];
	}

	/**
	 * @param int $type room type
	 * @param string $name room name
	 * @param IUser|null $owner creator; the room of a file has none
	 * @param string $objectType object the room is bound to, empty for a group
	 * @param string $objectId id of that object
	 * @return TalkFakeRoom room
	 */
	public function createConversation(int $type, string $name, ?IUser $owner, string $objectType = '', string $objectId = ''): TalkFakeRoom {
		if ($objectType !== '') {
			$token = 'fileroom' . count($this->created);
			$this->created[] = ['kind' => $type, 'name' => $name, 'owner' => $owner?->getUID(), 'object' => $objectType . ':' . $objectId, 'token' => $token];
			return $this->chat->rooms[$token] = new TalkFakeRoom($token, $name, $objectType, $objectId);
		}
		$token = 'group00' . count($this->created);
		$this->created[] = ['kind' => $type, 'name' => $name, 'owner' => $owner?->getUID(), 'token' => $token];
		return $this->chat->rooms[$token] = new TalkFakeRoom($token, $name);
	}

	/**
	 * @param string $objectName name of the object
	 * @return string the name Talk 24.0.6/25.0.6 gives the room of that object
	 */
	public function prepareConversationName(string $objectName): string {
		return rtrim(mb_substr(ltrim($objectName), 0, 64));
	}

	/**
	 * @param TalkFakeRoom $room room
	 * @param array $users invited accounts
	 * @param IUser $owner inviter
	 * @return void
	 */
	public function addUsers(TalkFakeRoom $room, array $users, IUser $owner): void {
		$this->invited[] = ['room' => $room->getToken(), 'users' => $users, 'by' => $owner->getUID()];
	}

	/**
	 * @param TalkFakeRoom $room room
	 * @param string $uid account
	 * @param bool|string $session session
	 * @return TalkFakeParticipant member
	 */
	public function getParticipant(TalkFakeRoom $room, string $uid, bool|string $session = false): TalkFakeParticipant {
		// alice takes part in every room but a file room, which she enters only by joining it.
		if ($room->getObjectType() === TalkFakeRoom::OBJECT_TYPE_FILE && !in_array($room->getToken(), array_column($this->joined, 'room'), true)) {
			throw new TalkFakeParticipantNotFound();
		}
		return new TalkFakeParticipant();
	}

	/**
	 * @param TalkFakeRoom $room room
	 * @param string $uid account
	 * @return TalkFakeParticipant the participant as the database holds it now
	 */
	public function getParticipantWithActiveSession(TalkFakeRoom $room, string $uid): TalkFakeParticipant {
		return $this->getParticipant($room, $uid);
	}

	/**
	 * joinRoom() as Talk's Files listener lets it through: the account becomes a lasting participant of the file room.
	 *
	 * @param object $roomService RoomService of the call
	 * @param TalkFakeRoom $room room
	 * @param IUser $user account
	 * @param string $password password sent
	 * @param bool $passed whether the password protection counts as passed
	 * @return TalkFakeParticipant the participant of the session the join opened
	 */
	public function joinRoom(object $roomService, TalkFakeRoom $room, IUser $user, string $password, bool $passed = false): TalkFakeParticipant {
		$this->joined[] = ['room' => $room->getToken(), 'user' => $user->getUID(), 'password' => $password, 'passed' => $passed];
		return new TalkFakeParticipant();
	}

	/**
	 * @param TalkFakeRoom $room room
	 * @param TalkFakeParticipant $participant the participant of the session
	 * @param bool $duplicated whether the session is a duplicate
	 * @return void the session is gone
	 */
	public function leaveRoomAsSession(TalkFakeRoom $room, TalkFakeParticipant $participant, bool $duplicated = false): void {
		$this->left[] = $room->getToken();
	}

	/**
	 * @param TalkFakeRoom $room room
	 * @return void all members already present
	 */
	public function ensureOneToOneRoomIsFilled(TalkFakeRoom $room): void {
	}
}
