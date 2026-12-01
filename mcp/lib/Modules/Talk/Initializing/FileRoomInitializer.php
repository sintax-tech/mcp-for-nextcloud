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
use OCA\Mcp\Modules\Talk\Failures\FileRoomUncertainException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomAnswers;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Starts the conversation of a file once: every precondition again, the lookup right before the creation, one
 * createConversation, then a read back that says what Talk now binds to the file.
 *
 * Talk has no unique key on the object of a room, so two starts at the same moment can both create one; Talk then
 * serves the oldest. That outcome is reported as it is read back. A createConversation() that fails once called is
 * uncertain, not refused: Talk inserts the room before its creation listeners run, so the room may exist without a
 * token for this call, and no lookup can tell it from a concurrent one. Nothing is retried, and no room is deleted,
 * because deleting a conversation is not something this tool may decide. The creator does not become a participant:
 * Talk adds people to the room of a file only when they join it.
 */
final class FileRoomInitializer {
	/**
	 * @param FileRoomPrecondition $precondition the checks of the plan, run again
	 * @param TalkFileRooms $rooms Talk's creation and lookup
	 * @param LoggerInterface $logger the cause of an uncertain creation, for the administrator
	 */
	public function __construct(
		private FileRoomPrecondition $precondition,
		private TalkFileRooms $rooms,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $path the file in the actor's tree
	 * @return array<string, mixed> the outcome as read back, or uncertain when Talk failed during the creation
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
		} catch (FileRoomUncertainException $e) {
			$this->logger->warning('Talk may have created the room of file {file} without confirming it: {exception}', [
				'app' => 'mcp',
				'file' => $draft->file->id,
				'exception' => ExceptionDetails::describe($e->getPrevious() ?? $e),
			]);
			return FileRoomAnswers::result(FileRoomAnswers::UNCERTAIN, $draft);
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
