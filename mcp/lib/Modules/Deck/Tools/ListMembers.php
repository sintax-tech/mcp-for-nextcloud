<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberSchema;
use OCA\Mcp\Modules\Deck\Sharing\ListMembersHandler;

/** List the Deck board owner, access entries, and eligible assignees. */
final class ListMembers implements Tool {
	/** @param ListMembersHandler $handler Scoped board membership reader. */
	public function __construct(private ListMembersHandler $handler) {}

	/** @return ToolDefinition Read-only board membership definition. */
	public static function definition(): ToolDefinition {
		return DeckMemberSchema::read();
	}

	/** @param array<string,mixed> $arguments Validated board identity.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Authorized membership listing. */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments['board_id'], $context->userId);
	}
}
