<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\L10n\Translator;

/** Translated titles keyed by the Deck tool names. */
final class DeckToolTitles {
	/** Static title map. */
	private function __construct() {}

	/** @param string $name Exact tool name. @return string|null Translated Deck title if the name is known. */
	public static function known(string $name): ?string {
		return match ($name) {
			'deck_list_boards' => Translator::t('List Deck boards'),
			'deck_list_stacks' => Translator::t('List Deck lists'),
			'deck_create_label' => Translator::t('Create Deck label'),
			'deck_list_comments' => Translator::t('List Deck card comments'),
			'deck_create_comment' => Translator::t('Post Deck card comment'),
			'deck_edit_comment' => Translator::t('Edit Deck card comment'),
			'deck_delete_comment' => Translator::t('Delete Deck card comment'),
			'deck_list_archived' => Translator::t('List archived Deck cards'),
			'deck_list_deleted' => Translator::t('List deleted Deck items'),
			'deck_compare_labels' => Translator::t('Compare Deck board labels'),
			'deck_align_labels' => Translator::t('Align Deck board labels'),
			'deck_clone_board' => Translator::t('Duplicate Deck board'),
			'deck_edit_board' => Translator::t('Edit Deck board'),
			'deck_set_board_archived' => Translator::t('Set Deck board archive state'),
			'deck_edit_stack' => Translator::t('Rename Deck list'),
			'deck_reorder_stacks' => Translator::t('Reorder Deck lists'),
			'deck_restore_item' => Translator::t('Restore Deck item'),
			'deck_list_members' => Translator::t('List Deck board members'),
			'deck_add_member' => Translator::t('Add Deck board member'),
			'deck_set_member_permissions' => Translator::t('Change Deck board member permissions'),
			'deck_remove_member' => Translator::t('Remove Deck board member'),
			'deck_update_label' => Translator::t('Change Deck label'),
			'deck_delete_label' => Translator::t('Delete Deck label'),
			'deck_list_labels' => Translator::t('List Deck labels'),
			'deck_edit_card_labels' => Translator::t('Change Deck card labels'),
			'deck_list_cards' => Translator::t('List Deck cards'),
			'deck_list_card_files' => Translator::t('List Deck card files'),
			'deck_unlink_card_file' => Translator::t('Unlink Deck card file'),
			'deck_link_card_file' => Translator::t('Link file to Deck card'),
			'deck_add_card_dependency' => Translator::t('Add Deck card dependency'),
			'deck_remove_card_dependency' => Translator::t('Remove Deck card dependency'),
			'deck_read_card_dependencies' => Translator::t('Read Deck card dependencies'),
			'deck_read_card' => Translator::t('Read Deck card'),
			'deck_create_card' => Translator::t('Create card in Deck'),
			'deck_edit_card' => Translator::t('Edit Deck card'),
			'deck_move_card' => Translator::t('Move card in Deck'),
			'deck_clone_card' => Translator::t('Clone card in Deck'),
			'deck_delete_card' => Translator::t('Delete Deck card'),
			'deck_followup_cards' => Translator::t('Follow up on Deck tasks'),
			'deck_create_board' => Translator::t('Create Deck board'),
			'deck_create_stack' => Translator::t('Create list in Deck'),
			'deck_delete_stack' => Translator::t('Delete Deck list'),
			'deck_delete_board' => Translator::t('Delete Deck board'),
			'deck_set_card_done' => Translator::t('Change Deck card completion'),
			'deck_set_card_archived' => Translator::t('Change Deck card archive state'),
			default => null,
		};
	}
}
