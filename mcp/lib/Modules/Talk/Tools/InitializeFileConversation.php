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
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationHandler;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationPreview;
use OCA\Mcp\Modules\Talk\Presentation\FileRoomAnswers;
use OCA\Mcp\Modules\Talk\Presentation\TalkDescriptions;
use OCA\Mcp\Modules\Talk\Presentation\TalkSchema;

/** Publishes talk_initialize_file_conversation: the plan, then the room of the file created once. */
final class InitializeFileConversation implements WriteTool {
	/** Grant operation of starting and joining the conversation of a file; it starts denied everywhere. */
	public const OPERATION = 'file.initialize';

	/**
	 * @param InitializeFileConversationHandler $handler the checks, the creation and the read back
	 * @param InitializeFileConversationPreview $plans the side-effect-free plan
	 */
	public function __construct(private InitializeFileConversationHandler $handler, private InitializeFileConversationPreview $plans) {
	}

	/** @return ToolDefinition the public definition, without resolving native services */
	public static function definition(): ToolDefinition {
		return TalkSchema::definition(
			FileRoomAnswers::TOOL, self::OPERATION, TalkDescriptions::TOOL_INITIALIZE_FILE_CONVERSATION,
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
