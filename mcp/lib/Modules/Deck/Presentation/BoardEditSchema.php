<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Deck\Organization\BoardEditPlan;
use OCA\Mcp\Modules\Deck\Structure\BoardBlueprint;

/** Defines the four confirmed Deck board management tools. */
final class BoardEditSchema {
	/** @param string $tool Published tool name.
	 * @return ToolDefinition Strict schema with the shared board management grant. */
	public static function definition(string $tool): ToolDefinition {
		$title = DeckSchema::string('New title.', 1, BoardBlueprint::MAX_TITLE_LENGTH);
		[$description, $fields, $required, $capability] = match ($tool) {
			BoardEditPlan::EDIT_BOARD => ['Change the title or color of a Deck board you manage.', [
				'title' => $title, 'color' => DeckSchema::string('Six hexadecimal digits, optionally prefixed with #.', 6, 7),
			], [], 'deck.board-update'],
			BoardEditPlan::ARCHIVE => ['Archive or reactivate a Deck board you manage, for all members.', [
				'archived' => ['type' => 'boolean', 'description' => 'True to archive; false to reactivate.'],
			], ['archived'], 'deck.board-update'],
			BoardEditPlan::EDIT_LIST => ['Rename a Deck list on an active board you manage.', [
				'stack_id' => DeckSchema::integer('Deck list ID.', 1), 'title' => $title,
			], ['stack_id', 'title'], 'deck.stack-update'],
			BoardEditPlan::REORDER => ['Set the full list order on an active Deck board you manage.', [
				'stack_ids' => ['type' => 'array', 'items' => DeckSchema::integer('Deck list ID.', 1),
					'description' => 'Every current list ID, exactly once, in the desired order.'],
			], ['stack_ids'], 'deck.stack-reorder'],
		};
		return new ToolDefinition($tool, 'deck', 'boards', $description
			. ' Preview first. After approval, repeat with confirm:true and plan_state. Include confirm_shared:true when the plan requires it.',
			DeckSchema::schema(['board_id' => DeckSchema::integer('Deck board ID.', 1)] + $fields + [
				PlanState::ARGUMENT => PlanState::property(),
				'confirm_shared' => ['type' => 'boolean', 'description' => 'Approval to change a shared board or one owned by someone else.'],
			], ['board_id', ...$required]), 'deck', requires: [$capability]);
	}
}
