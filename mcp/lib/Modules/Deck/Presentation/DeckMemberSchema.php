<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Deck\Sharing\ListMembersHandler;

/** Shared board membership argument shapes. */
final class DeckMemberSchema {
	/** @return ToolDefinition Read-only membership inventory. */
	public static function read(): ToolDefinition {
		return new ToolDefinition('deck_list_members', 'deck', 'read',
			'List a Deck board owner, access entries, and eligible assignees. Use next_offset to page both lists.',
			DeckSchema::schema([
				'board_id' => DeckSchema::integer('Deck board ID.', 1),
				'limit' => DeckSchema::integer('Maximum entries in each list.', 1, ListMembersHandler::MAX_LIMIT, ListMembersHandler::DEFAULT_LIMIT),
				'offset' => DeckSchema::integer('Entries to skip in each list.', 0, ListMembersHandler::MAX_OFFSET, 0),
			], ['board_id']),
			'deck', requires: ['deck.members']);
	}

	/** @param string $name Tool name.
	 * @param string $description Native change description.
	 * @param string $kind Add, update or remove.
	 * @return ToolDefinition Signed write under the share grant. */
	public static function write(string $name, string $description, string $kind): ToolDefinition {
		$fields = ['board_id' => DeckSchema::integer('Deck board ID.', 1)];
		$fields += $kind === 'add' ? [
			'type' => ['type' => 'string', 'enum' => ['user', 'group', 'team'], 'description' => 'Local recipient type.'],
			'participant_id' => DeckSchema::string('Exact Nextcloud user, group or team ID.', 1, 64),
		] : ['acl_id' => DeckSchema::integer('ID of the access entry on this board.', 1)];
		if ($kind !== 'remove') {
			$fields += [
				'edit' => ['type' => 'boolean', 'description' => 'Allow editing.'],
				'share' => ['type' => 'boolean', 'description' => 'Allow sharing.'],
				'manage' => ['type' => 'boolean', 'description' => 'Allow managing the board.'],
			];
		}
		return new ToolDefinition($name, 'deck', 'share', $description
			. ' After explicit approval repeat with confirm:true and the plan_state. Use confirm_shared:true when the plan requires it.',
			DeckSchema::schema($fields + [
				PlanState::ARGUMENT => PlanState::property(),
				'confirm_shared' => ['type' => 'boolean',
					'description' => 'Set to true only after explicit approval of new or increased access, or a change to a board owned by somebody else.'],
			], array_keys($fields)), 'deck', destructiveHint: $kind === 'remove', requires: ['deck.members', 'deck.member-writes']);
	}
}
