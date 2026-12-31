<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Deck\Trash\ListTrashHandler;

/** Typed arguments for the archive, trash and native restore. */
final class DeckTrashSchema {
	/** @param bool $archived True for the archive. @return ToolDefinition Validated read definition. */
	public static function listing(bool $archived): ToolDefinition {
		$description = $archived
			? 'List archived Deck cards of a board. Use next_offset to get the next page.'
			: 'List items in the Deck trash with their restoration deadline. Pass board_id for its cards and lists, or omit it for your deleted boards. Use next_offset to get the next page.';
		return new ToolDefinition($archived ? 'deck_list_archived' : 'deck_list_deleted', 'deck', 'read', $description,
			DeckSchema::schema([
				'board_id' => DeckSchema::integer($archived ? 'Deck board ID.' : 'Deck board ID. Omit it to list your deleted boards.', 1),
				'limit' => DeckSchema::integer('Maximum items per page.', 1, ListTrashHandler::MAX_LIMIT, ListTrashHandler::DEFAULT_LIMIT),
				'offset' => DeckSchema::integer('Items to skip.', 0, ListTrashHandler::MAX_OFFSET, 0),
			], $archived ? ['board_id'] : []), 'deck', requires: [$archived ? 'deck.archive-read' : 'deck.trash-read']);
	}

	/** @return ToolDefinition Validated restore definition requiring a signed plan. */
	public static function restore(): ToolDefinition {
		return new ToolDefinition('deck_restore_item', 'deck', 'delete',
			'Restore a deleted Deck card, list or board with its original ID. Preview first. After explicit approval, pass confirm:true and plan_state, plus confirm_shared:true for a board owned by somebody else.',
			DeckSchema::schema([
				'type' => ['type' => 'string', 'enum' => ['card', 'stack', 'board'], 'description' => 'Type of the deleted Deck item.'],
				'id' => DeckSchema::integer('ID of the deleted Deck item.', 1),
				PlanState::ARGUMENT => PlanState::property(),
				'confirm_shared' => ['type' => 'boolean', 'description' => 'Confirm a restore on a board owned by somebody else.'],
			], ['type', 'id']), 'deck', requires: ['deck.trash-restore']);
	}
}
