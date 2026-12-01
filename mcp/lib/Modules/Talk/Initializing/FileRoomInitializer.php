<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Initializing;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\FileAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomAnswers;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use Throwable;

/**
 * Starts the conversation of a file once: every precondition again, the lookup right before the creation, one
 * createConversation, then a read back that says what Talk now binds to the file.
 *
 * Talk has no unique key on the object of a room, so two starts at the same moment can both create one; Talk then
 * serves the oldest. That outcome is reported as it is read back. Nothing is retried, and no room is deleted, because
 * deleting a conversation is not something this tool may decide. The creator does not become a participant: Talk adds
 * people to the room of a file only when they join it.
 */
final class FileRoomInitializer {
	/**
	 * @param FileRoomPrecondition $precondition the checks of the plan, run again
	 * @param TalkFileRooms $rooms Talk's creation and lookup
	 */
	public function __construct(
		private FileRoomPrecondition $precondition,
		private TalkFileRooms $rooms,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $path the file in the actor's tree
	 * @return array<string, mixed> the outcome as read back
	 * @throws FileAccessException When the file is missing or out of the actor's reach
	 * @throws ConversationAccessException When Talk would not start the conversation, already has one, or refuses it
	 * @throws PolicyUnavailable When the files.read grant or the Files scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function initialize(string $userId, string $path): array {
		try {
			$draft = $this->precondition->check($userId, $path);
		} catch (FileAccessException|ConversationAccessException|PolicyUnavailable|TalkUnavailableException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new ConversationAccessException(Messages::conversationNotCreated(), $e);
		}
		try {
			$token = $this->rooms->create($userId, $draft->file->id, $draft->roomName);
		} catch (TalkUnavailableException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new ConversationAccessException(Messages::conversationNotCreated(), $e);
		}
		return FileRoomAnswers::result($this->readBack($userId, $draft->file->id, $token), $draft);
	}

	/**
	 * @param string $userId authenticated actor
	 * @param int $fileId native file id
	 * @param string $token token of the room this call created
	 * @return string FileRoomAnswers::CREATED, CONCURRENT or UNVERIFIED
	 */
	private function readBack(string $userId, int $fileId, string $token): string {
		try {
			$found = $this->rooms->existing($userId, $fileId);
		} catch (Throwable) {
			return FileRoomAnswers::UNVERIFIED;
		}
		return match ($found) {
			$token => FileRoomAnswers::CREATED,
			null => FileRoomAnswers::UNVERIFIED,
			default => FileRoomAnswers::CONCURRENT,
		};
	}
}
