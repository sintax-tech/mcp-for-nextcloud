<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberSchema;
use OCA\Mcp\Modules\Deck\Sharing\{MemberPlan, MemberWrite};

/** Add a user, group or team to a Deck board. Deck notifies local users and groups. */
final class AddMember implements WriteTool {
	private const TOOL = 'deck_add_member';

	/** @param MemberWrite $handler Approved native mutation.
	 * @param MemberPlan $planner Read-only confirmation preparation. */
	public function __construct(private MemberWrite $handler, private MemberPlan $planner) {}

	/** @return ToolDefinition Explicitly confirmed write definition. */
	public static function definition(): ToolDefinition {
		return DeckMemberSchema::write(self::TOOL, 'Add a user, group or team to a Deck board. Deck notifies local users and groups.', 'add');
	}

	/** @param array<string,mixed> $arguments Validated change arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Verified membership change. */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute(self::TOOL, $arguments, $context->userId);
	}

	/** @param array<string,mixed> $arguments Validated change arguments.
	 * @param ToolContext $context Authenticated caller.
	 * @return array<string,mixed> Signed read-only change plan. */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->preview(self::TOOL, $arguments, $context->userId);
	}
}
