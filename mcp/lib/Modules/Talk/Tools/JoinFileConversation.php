<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationHandler;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationPreview;
use OCA\Mcp\Modules\Talk\Presentation\FileJoinAnswers;
use OCA\Mcp\Modules\Talk\Presentation\TalkDescriptions;
use OCA\Mcp\Modules\Talk\Presentation\TalkSchema;

/** Publishes talk_join_file_conversation: the plan, then the actor joined to the room of the file once. */
final class JoinFileConversation implements WriteTool {
	/**
	 * @param JoinFileConversationHandler $handler the checks, the join, the session leave and the read back
	 * @param JoinFileConversationPreview $plans the side-effect-free plan
	 */
	public function __construct(private JoinFileConversationHandler $handler, private JoinFileConversationPreview $plans) {
	}

	/** @return ToolDefinition the public definition, under the grant of starting a file conversation */
	public static function definition(): ToolDefinition {
		return TalkSchema::definition(
			FileJoinAnswers::TOOL, InitializeFileConversation::OPERATION, TalkDescriptions::TOOL_JOIN_FILE_CONVERSATION,
			['path' => TalkSchema::path()],
			['path'],
		);
	}

	/**
	 * @param array<string,mixed> $arguments validated MCP arguments
	 * @param ToolContext $context authenticated caller
	 * @return array<string,mixed> MCP result envelope
	 * @throws \InvalidArgumentException for a malformed path
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the grant or the Files scope cannot be read
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/**
	 * @param array<string,mixed> $arguments validated MCP arguments
	 * @param ToolContext $context authenticated caller
	 * @return array<string,mixed> the confirmation plan
	 * @throws \InvalidArgumentException for a malformed path
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the grant or the Files scope cannot be read
	 * @throws \OCA\Mcp\Mcp\Tools\Results\ToolFailure when the confirmed call would be refused
	 */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
