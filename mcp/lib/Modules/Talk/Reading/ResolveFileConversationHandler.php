<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Reading;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\FileAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Locating\FileConversationFinder;
use OCA\Mcp\Modules\Talk\Presentation\FileConversationView;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use OCA\Mcp\Modules\Talk\Presentation\ToolResult;
use OCA\Mcp\Modules\Talk\TalkArguments;

/**
 * talk_resolve_file_conversation: the file at a path of the actor's tree and its existing Talk conversation.
 *
 * Files is decided first and on its own (files.read, Guests, scope, exclusions and every alias): a file the actor may
 * not reach through Files is "file not found or not accessible", exactly like a missing one, and no Talk lookup
 * runs for it. Talk is decided next, with the participant and lobby checks of talk_read_messages. Nothing is
 * created, joined, opened or marked as read.
 */
final class ResolveFileConversationHandler {
	/**
	 * @param TalkArguments $arguments the path argument of the Talk tools
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file in the actor's tree, every alias checked
	 * @param FileConversationFinder $finder the file's existing room, after the Talk read checks
	 * @param FileConversationView $view the answer, with no room data when there is no readable conversation
	 * @param TalkErrors $errors the refusal and logging boundary of the Talk tools
	 */
	public function __construct(
		private TalkArguments $arguments,
		private FileAdmission $admission,
		private FileAliases $files,
		private FileConversationFinder $finder,
		private FileConversationView $view,
		private TalkErrors $errors,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated MCP arguments
	 * @param string $userId authenticated actor
	 * @return array<string,mixed> MCP result envelope
	 * @throws InvalidArgumentException for a malformed path
	 * @throws PolicyUnavailable when the grant or the Files scope cannot be read
	 */
	public function handle(array $arguments, string $userId): array {
		$path = $this->arguments->path($arguments);
		return $this->errors->call('talk_resolve_file_conversation', function () use ($path, $userId): array {
			$file = $this->admission->allows($userId) ? $this->files->byPath($userId, $path) : null;
			if ($file === null) {
				throw new FileAccessException(Messages::fileNotFound());
			}
			return ToolResult::success($this->view->result($file, $this->finder->find($userId, $file->id)));
		});
	}
}
