<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Joining;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Presentation\FileJoinAnswers;
use OCA\Mcp\Modules\Talk\Presentation\ToolResult;
use OCA\Mcp\Modules\Talk\TalkArguments;

/** The confirmed talk_join_file_conversation: the actor joins the room of the file once, read back. */
final class JoinFileConversationHandler {
	/**
	 * @param TalkArguments $arguments the path argument of the Talk tools
	 * @param FileRoomJoiner $joiner the checks, the join, the session leave and the read back
	 * @param TalkErrors $errors the refusal and logging boundary of the Talk tools
	 */
	public function __construct(
		private TalkArguments $arguments,
		private FileRoomJoiner $joiner,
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
		return $this->errors->write(FileJoinAnswers::TOOL, fn (): array => ToolResult::success($this->joiner->join($userId, $path)));
	}
}
