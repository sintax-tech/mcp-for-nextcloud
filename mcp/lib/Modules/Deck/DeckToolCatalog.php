<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck;

/** Preserves the Deck tool order; dependency tools carry the existing capability key. */
final class DeckToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> existing tools in publication order */
	public const TOOLS = [
		\OCA\Mcp\Modules\Deck\Tools\ListBoards::class,
		\OCA\Mcp\Modules\Deck\Tools\ListLabels::class,
		\OCA\Mcp\Modules\Deck\Tools\ListCardFiles::class,
		\OCA\Mcp\Modules\Deck\Tools\UnlinkCardFile::class,
		\OCA\Mcp\Modules\Deck\Tools\LinkCardFile::class,
		\OCA\Mcp\Modules\Deck\Tools\EditCardLabels::class,
		\OCA\Mcp\Modules\Deck\Tools\ListStacks::class,
		\OCA\Mcp\Modules\Deck\Tools\ListCards::class,
		\OCA\Mcp\Modules\Deck\Tools\ReadCard::class,
		\OCA\Mcp\Modules\Deck\Tools\CreateCard::class,
		\OCA\Mcp\Modules\Deck\Tools\EditCard::class,
		\OCA\Mcp\Modules\Deck\Tools\MoveCard::class,
		\OCA\Mcp\Modules\Deck\Tools\DeleteCard::class,
		\OCA\Mcp\Modules\Deck\Tools\FollowupCards::class,
		\OCA\Mcp\Modules\Deck\Tools\CreateBoard::class,
		\OCA\Mcp\Modules\Deck\Tools\CreateStack::class,
		\OCA\Mcp\Modules\Deck\Tools\DeleteStack::class,
		\OCA\Mcp\Modules\Deck\Tools\DeleteBoard::class,
		\OCA\Mcp\Modules\Deck\Tools\ReadCardDependencies::class,
		\OCA\Mcp\Modules\Deck\Tools\AddCardDependency::class,
		\OCA\Mcp\Modules\Deck\Tools\RemoveCardDependency::class,
		\OCA\Mcp\Modules\Deck\Tools\SetCardDone::class,
		\OCA\Mcp\Modules\Deck\Tools\SetCardArchived::class,
		\OCA\Mcp\Modules\Deck\Tools\CreateLabel::class,
		\OCA\Mcp\Modules\Deck\Tools\UpdateLabel::class,
		\OCA\Mcp\Modules\Deck\Tools\DeleteLabel::class,
		\OCA\Mcp\Modules\Deck\Tools\CloneCard::class,
		\OCA\Mcp\Modules\Deck\Tools\ListComments::class,
		\OCA\Mcp\Modules\Deck\Tools\CreateComment::class,
		\OCA\Mcp\Modules\Deck\Tools\EditComment::class,
		\OCA\Mcp\Modules\Deck\Tools\DeleteComment::class,
		\OCA\Mcp\Modules\Deck\Tools\ListMembers::class,
		\OCA\Mcp\Modules\Deck\Tools\AddMember::class,
		\OCA\Mcp\Modules\Deck\Tools\SetMemberPermissions::class,
		\OCA\Mcp\Modules\Deck\Tools\RemoveMember::class,
		\OCA\Mcp\Modules\Deck\Tools\ListArchived::class,
		\OCA\Mcp\Modules\Deck\Tools\ListDeleted::class,
		\OCA\Mcp\Modules\Deck\Tools\RestoreItem::class,
		\OCA\Mcp\Modules\Deck\Tools\EditBoard::class,
		\OCA\Mcp\Modules\Deck\Tools\SetBoardArchived::class,
		\OCA\Mcp\Modules\Deck\Tools\EditStack::class,
		\OCA\Mcp\Modules\Deck\Tools\ReorderStacks::class,
		\OCA\Mcp\Modules\Deck\Tools\CloneBoard::class,
		\OCA\Mcp\Modules\Deck\Tools\CompareLabels::class,
		\OCA\Mcp\Modules\Deck\Tools\AlignLabels::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'deck_unlink_card_file' => false,
		'deck_link_card_file' => false,
		'deck_edit_card_labels' => [['kind' => 'card', 'id' => 'id']],
		'deck_create_card' => [['kind' => 'card', 'id' => 'id']],
		'deck_edit_card' => [['kind' => 'card', 'id' => 'id']],
		'deck_move_card' => [['kind' => 'card', 'id' => 'id']],
		'deck_delete_card' => false,
		'deck_create_board' => false,
		'deck_create_stack' => false,
		'deck_delete_stack' => false,
		'deck_delete_board' => false,
		'deck_add_card_dependency' => [['kind' => 'card', 'id' => 'origin.id']],
		'deck_remove_card_dependency' => false,
		'deck_set_card_done' => [['kind' => 'card', 'id' => 'id']],
		'deck_set_card_archived' => [['kind' => 'card', 'id' => 'id']],
		'deck_create_label' => false,
		'deck_update_label' => false,
		'deck_delete_label' => false,
		'deck_clone_card' => [['kind' => 'card', 'id' => 'id']],
		'deck_create_comment' => [['kind' => 'card', 'id' => 'card_id']],
		'deck_edit_comment' => [['kind' => 'card', 'id' => 'card_id']],
		'deck_delete_comment' => false,
		'deck_add_member' => false,
		'deck_set_member_permissions' => false,
		'deck_remove_member' => false,
		'deck_restore_item' => false,
		'deck_edit_board' => false,
		'deck_set_board_archived' => false,
		'deck_edit_stack' => false,
		'deck_reorder_stacks' => false,
		'deck_clone_board' => false,
		'deck_align_labels' => false,
	];

	/** Constant holder. */
	private function __construct() {
	}
}
