<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Joining;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\FileAccessException;
use OCA\Mcp\Modules\Talk\Failures\FileRoomUncertainException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRoomSessions;
use OCA\Mcp\Modules\Talk\Presentation\FileJoinAnswers;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Joins the conversation of a file once: every precondition again, joinRoom() — whose Files listener adds the actor
 * as a persistent participant, as when they open the file's chat in Files —, leaveRoomAsSession() for the session the
 * join opened, then a read back of the participation from the database, never from Talk's participant cache.
 *
 * A joinRoom() that fails once called, other than Talk's own refusal, is uncertain: the listener may have added the
 * actor before the failure. A session that cannot be closed is reported open; it times out by itself. Nothing is
 * retried, and no participant or room is removed, because undoing a join is not something this tool may decide.
 */
final class FileRoomJoiner {
	/**
	 * @param FileRoomJoinPrecondition $precondition the checks of the plan, run again
	 * @param TalkFileRoomSessions $sessions Talk's join, leave and participation
	 * @param LoggerInterface $logger the causes of an uncertain join or an open session, for the administrator
	 */
	public function __construct(
		private FileRoomJoinPrecondition $precondition,
		private TalkFileRoomSessions $sessions,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $path the file in the actor's tree
	 * @return array<string, mixed> the outcome as read back, or uncertain when Talk failed during the join
	 * @throws FileAccessException When the file is missing or out of the actor's direct reach
	 * @throws ConversationAccessException When the file has no room, the actor takes part already, or Talk refuses
	 * @throws PolicyUnavailable When the files.read grant or the Files scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When Talk fails before the join
	 */
	public function join(string $userId, string $path): array {
		$draft = $this->precondition->check($userId, $path);
		try {
			$participant = $this->sessions->join($userId, $draft->room);
		} catch (FileRoomUncertainException $e) {
			$this->warn('Talk may have joined {user} to the room of file {file} without confirming it: {exception}', $userId, $draft, $e);
			return FileJoinAnswers::unconfirmed(FileJoinAnswers::UNCERTAIN, $draft->file);
		}
		$closed = true;
		try {
			$this->sessions->leave($userId, $draft->room, $participant);
		} catch (Throwable $e) {
			$closed = false;
			$this->warn('Talk could not close the session MCP opened for {user} in the room of file {file}: {exception}', $userId, $draft, $e);
		}
		try {
			$joined = $this->sessions->participatesNow($userId, $draft->room);
		} catch (Throwable) {
			$joined = false;
		}
		return $joined ? FileJoinAnswers::joined($draft->file, (string)$draft->room->getToken(), $closed)
			: FileJoinAnswers::unconfirmed(FileJoinAnswers::UNVERIFIED, $draft->file);
	}

	/**
	 * @param string $message log message
	 * @param string $userId authenticated actor
	 * @param FileJoinDraft $draft the file
	 * @param Throwable $e the failure, logged by class and code only
	 * @return void
	 */
	private function warn(string $message, string $userId, FileJoinDraft $draft, Throwable $e): void {
		$this->logger->warning($message, [
			'app' => 'mcp',
			'user' => $userId,
			'file' => $draft->file->id,
			'exception' => ExceptionDetails::describe($e->getPrevious() ?? $e),
		]);
	}
}
