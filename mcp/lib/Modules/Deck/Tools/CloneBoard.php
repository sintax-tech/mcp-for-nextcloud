<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Deck\Cloning\{BoardCloneHandler, BoardClonePreview};
use OCA\Mcp\Modules\Deck\Integration\BoardCloneApi;
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;

/** Catalog entry for native Deck board duplication. */
final class CloneBoard implements WriteTool {
	/** @param BoardCloneHandler $handler Confirmed native effect. @param BoardClonePreview $planner Read-only preview. */
	public function __construct(private BoardCloneHandler $handler, private BoardClonePreview $planner) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return new ToolDefinition(BoardCloneApi::TOOL, 'deck', 'create',
			'Duplicate a Deck board, including its lists, board labels and access. Optionally copy cards. Preview first and approve with confirm:true and plan_state. Include confirm_shared:true when the plan requires it.',
			DeckSchema::schema([
				'board_id' => DeckSchema::integer('Source Deck board ID.', 1),
				'with_cards' => ['type' => 'boolean', 'description' => 'Include active and archived cards. Defaults to false.'],
				'with_assignments' => ['type' => 'boolean', 'description' => 'With cards, also copy their assignments. Defaults to false.'],
				'with_labels' => ['type' => 'boolean', 'description' => 'With cards, keep their attached labels. Defaults to false. Board labels are always copied.'],
				'with_due_date' => ['type' => 'boolean', 'description' => 'With cards, also copy their due dates. Defaults to false.'],
				'confirm_shared' => ['type' => 'boolean', 'description' => 'Approval to copy existing access or use a board owned by someone else.'],
				PlanState::ARGUMENT => PlanState::property(),
			], ['board_id']), 'deck', requires: [BoardCloneApi::KEY], grantAllOf: ['share']);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->prepare($arguments, $context->userId)[1];
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->execute($arguments, $context->userId);
	}
}
