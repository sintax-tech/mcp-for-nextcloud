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
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRoomSessions;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Presentation\FileJoinMessages;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use Throwable;

/**
 * Everything that must hold, now, before the actor joins the conversation of a file; the plan checks it and the
 * confirmed call checks it again. Files is decided first and on its own (files.read, Guests, scope, exclusions and
 * every alias), so a file the actor may not reach is "file not found or not accessible" and Talk is not asked. Then
 * the check Talk's Files listener applies to a join, direct access to the file: without it the listener would cancel
 * the join and Talk would remove the actor from the room, so the tool refuses first. Then the room of the file, which
 * must exist and satisfy the Talk scope, before the actor's participation is asked, which must not exist.
 */
final class FileRoomJoinPrecondition {
	/**
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file in the actor's tree, every alias checked
	 * @param TalkFileRooms $rooms Talk's own check of direct access to the file
	 * @param TalkFileRoomSessions $sessions the room of the file and the actor's participation
	 * @param FileRoomJoinScope $scope The room selection, before participation or preview projection
	 */
	public function __construct(
		private FileAdmission $admission,
		private FileAliases $files,
		private TalkFileRooms $rooms,
		private TalkFileRoomSessions $sessions,
		private FileRoomJoinScope $scope,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $path the file in the actor's tree
	 * @return FileJoinDraft the file and its room
	 * @throws FileAccessException When the file is missing or out of the actor's direct reach, through Files or for Talk
	 * @throws ConversationAccessException When the file has no room, or the actor already takes part in it
	 * @throws PolicyUnavailable When the files.read grant, Files scope or Talk scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When Talk fails otherwise: an unknown answer is never taken as "no room" or "not a participant"
	 */
	public function check(string $userId, string $path): FileJoinDraft {
		$file = $this->admission->allows($userId) ? $this->files->byPath($userId, $path) : null;
		if ($file === null || $this->rooms->fileName($userId, $file->id) === null) {
			throw new FileAccessException(Messages::fileNotFound());
		}
		$room = $this->scope->require($userId, $this->sessions->room($userId, $file->id));
		if ($this->sessions->participates($userId, $room)) {
			throw new ConversationAccessException(FileJoinMessages::alreadyJoined());
		}
		return new FileJoinDraft($file, $room);
	}
}
