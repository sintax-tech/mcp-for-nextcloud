<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Initializing;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomAnswers;
use OCA\Mcp\Modules\Talk\TalkArguments;

/** The plan of talk_initialize_file_conversation: every precondition of the confirmed call, and nothing created. */
final class InitializeFileConversationPreview {
	/**
	 * @param TalkArguments $arguments the path argument of the Talk tools
	 * @param FileRoomPrecondition $precondition the checks the confirmed call runs again
	 * @param TalkErrors $errors the refusal and logging boundary of the Talk tools
	 */
	public function __construct(
		private TalkArguments $arguments,
		private FileRoomPrecondition $precondition,
		private TalkErrors $errors,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated MCP arguments
	 * @param string $userId authenticated actor
	 * @return array<string,mixed> the confirmation plan
	 * @throws InvalidArgumentException for a malformed path
	 * @throws PolicyUnavailable when the grant or the Files scope cannot be read
	 * @throws ToolFailure when the confirmed call would be refused
	 */
	public function plan(array $arguments, string $userId): array {
		$path = $this->arguments->path($arguments);
		return $this->errors->preview(FileRoomAnswers::TOOL, fn (): array => FileRoomAnswers::plan($this->precondition->check($userId, $path)));
	}
}
