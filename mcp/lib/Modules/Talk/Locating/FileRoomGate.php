<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use Throwable;

/**
 * The Files side of every conversation bound to a file: a Talk room whose object is a file is read or written only
 * while the actor also reaches that file through Files (files.read, Guests, scope, exclusions and every alias), checked
 * again on every call, so a revoked share or a newly excluded file closes the chat the same moment. Any other room is
 * untouched. A refusal is the same answer as a conversation that does not exist.
 */
final class FileRoomGate {
	/**
	 * @param TalkServices $talkServices the object type of file rooms
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file id in the actor's tree, every alias checked
	 */
	public function __construct(
		private TalkServices $talkServices,
		private FileAdmission $admission,
		private FileAliases $files,
	) {
	}

	/**
	 * The Files scope read before a conversation is looked up: any room may be a file room, so an unreadable scope
	 * must answer every token alike.
	 *
	 * @return void
	 * @throws PolicyUnavailable When the Files scope cannot be read
	 */
	public function assertScopeReadable(): void {
		$this->admission->assertScopeReadable();
	}

	/**
	 * Whether the room is bound to a file. A room whose binding cannot be read counts as one: it is then refused with
	 * the file rooms instead of being let through as an ordinary room.
	 *
	 * @param object $room native room
	 * @param string $userId authenticated actor
	 * @return bool whether the room needs the Files gate
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function isFileRoom(object $room, string $userId): bool {
		$objectType = $this->talkServices->fileObjectType($userId);
		try {
			return (string)$room->getObjectType() === $objectType;
		} catch (Throwable) {
			return true;
		}
	}

	/**
	 * The file of a room the actor already takes part in, when the room is bound to one.
	 *
	 * @param object $room native room
	 * @param string $userId authenticated actor
	 * @return FileTarget|null null for a room bound to no file
	 * @throws ConversationAccessException When the room is bound to a file the actor may not reach through Files
	 * @throws PolicyUnavailable When the Files grant or scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function fileOf(object $room, string $userId): ?FileTarget {
		$objectType = $this->talkServices->fileObjectType($userId);
		try {
			$isFile = (string)$room->getObjectType() === $objectType;
			$objectId = $isFile ? (string)$room->getObjectId() : '';
		} catch (Throwable $e) {
			throw new ConversationAccessException(Messages::conversationNotFound(), $e);
		}
		if (!$isFile) {
			return null;
		}
		$file = preg_match('/^[1-9]\d{0,18}$/', $objectId) === 1 && $this->admission->allows($userId)
			? $this->files->byId($userId, (int)$objectId)
			: null;
		return $file ?? throw new ConversationAccessException(Messages::conversationNotFound());
	}
}
