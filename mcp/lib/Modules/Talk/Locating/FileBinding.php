<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Presentation\Messages;

/**
 * The file a read or a reply names with `path`, held against the conversation it targets: the token must be the room
 * of that very file, so a token copied from another file or another room is refused instead of answered. The file is
 * resolved again on every call (Files gate and every alias), so a revoked share refuses even when the token is right.
 * A mismatch is the same answer as a conversation that does not exist. Without `path` nothing is added here: the
 * room's own file is still checked by {@see FileRoomGate} on every resolution.
 */
final class FileBinding {
	/**
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file at the path, every alias checked
	 * @param ConversationResolver $resolver the participant and lobby checks of talk_read_messages
	 */
	public function __construct(
		private FileAdmission $admission,
		private FileAliases $files,
		private ConversationResolver $resolver,
	) {
	}

	/**
	 * Holds a conversation already resolved for the call against the file the call names.
	 *
	 * @param string $userId authenticated actor
	 * @param Conversation $conversation the conversation the call writes in or reads from
	 * @param string|null $path the file the call names, or null when it names none
	 * @return void
	 * @throws ConversationAccessException When the conversation is not the room of that file, or the file cannot be reached
	 * @throws InvalidArgumentException When the path tries to leave the actor's tree
	 * @throws PolicyUnavailable When the Files grant or scope cannot be read
	 */
	public function assertBound(string $userId, Conversation $conversation, ?string $path): void {
		if ($path === null) {
			return;
		}
		$file = $this->admission->allows($userId) ? $this->files->byPath($userId, $path) : null;
		if ($file === null || $conversation->file === null || $conversation->file->id !== $file->id) {
			throw new ConversationAccessException(Messages::conversationNotFound());
		}
	}

	/**
	 * The same check for a read that resolves the conversation itself afterwards.
	 *
	 * @param string $userId authenticated actor
	 * @param string $token conversation token of the read
	 * @param string|null $path the file the read names, or null when it names none
	 * @return void
	 * @throws ConversationAccessException When the conversation is not readable or not the room of that file
	 * @throws InvalidArgumentException When the token is malformed or the path tries to leave the actor's tree
	 * @throws PolicyUnavailable When the Files grant or scope cannot be read
	 * @throws TalkUnavailableException When spreed is unavailable
	 */
	public function assertReadable(string $userId, string $token, ?string $path): void {
		if ($path !== null) {
			$this->assertBound($userId, $this->resolver->resolveForReading($userId, $token), $path);
		}
	}
}
