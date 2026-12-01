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
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomMessages;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use Throwable;

/**
 * Everything that must hold, now, before Talk may start the conversation of a file; the plan checks it and the
 * confirmed call checks it again. Files is decided first and on its own (files.read, Guests, scope, exclusions and
 * every alias), so a file the actor may not reach is "file not found or not accessible" and Talk is not asked. Then
 * Talk's own route preconditions, in its order: file conversations on, a regular file of the actor's tree, shared
 * with someone else or by a public link; then the password rule of public rooms, and last the lookup, so that in the
 * confirmed call nothing runs between it and the creation.
 */
final class FileRoomPrecondition implements FileRoomChecks {
	/**
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file in the actor's tree, every alias checked
	 * @param TalkFileRooms $rooms Talk's switch, file checks, password rule and lookup
	 */
	public function __construct(
		private FileAdmission $admission,
		private FileAliases $files,
		private TalkFileRooms $rooms,
	) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @param string $path the file in the actor's tree
	 * @return FileRoomDraft the file and the name of its future room
	 * @throws FileAccessException When the file is missing or out of the actor's reach, through Files or for Talk
	 * @throws ConversationAccessException When Talk would not start the conversation, or the file already has one
	 * @throws PolicyUnavailable When the files.read grant or the Files scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 * @throws Throwable When the lookup fails: an unknown answer is never taken as "no room"
	 */
	public function check(string $userId, string $path): FileRoomDraft {
		$file = $this->admission->allows($userId) ? $this->files->byPath($userId, $path) : null;
		if ($file === null) {
			throw new FileAccessException(Messages::fileNotFound());
		}
		if (!$this->rooms->enabled()) {
			throw new ConversationAccessException(FileRoomMessages::turnedOff());
		}
		$name = $this->rooms->fileName($userId, $file->id);
		if ($name === null) {
			throw new FileAccessException(Messages::fileNotFound());
		}
		if (!$this->rooms->shared($userId, $file->id)) {
			throw new ConversationAccessException(FileRoomMessages::notShared());
		}
		if ($this->rooms->passwordsEnforced($userId)) {
			throw new ConversationAccessException(FileRoomMessages::passwordsEnforced());
		}
		$draft = new FileRoomDraft($file, $this->rooms->roomName($userId, $name));
		if ($this->rooms->existing($userId, $file->id) !== null) {
			throw new ConversationAccessException(FileRoomMessages::alreadyExists());
		}
		return $draft;
	}
}
