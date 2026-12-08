<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Talk\Presentation\TalkDescriptions;
use OCA\Mcp\Modules\Talk\Presentation\TalkSchema;
use OCA\Mcp\Modules\Talk\Reading\ResolveFileConversationHandler;

/** Publishes talk_resolve_file_conversation, the read-only lookup of the existing Talk conversation of a file. */
final class ResolveFileConversation implements Tool {
	/**
	 * @param ResolveFileConversationHandler $handler the Files then Talk lookup and its answer
	 */
	public function __construct(private ResolveFileConversationHandler $handler) {
	}

	/** @return ToolDefinition the public definition, without resolving native services */
	public static function definition(): ToolDefinition {
		return TalkSchema::definition(
			'talk_resolve_file_conversation', 'read', TalkDescriptions::TOOL_RESOLVE_FILE_CONVERSATION,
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
}
