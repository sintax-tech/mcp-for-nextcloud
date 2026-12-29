<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\L10n\Translator;

/**
 * Translated display title map for MCP tools, keyed by technical tool name.
 */
final class ToolTitles {
	private function __construct() {
	}

	/**
	 * Human-readable title for a tool in the language of the current user, falling back to the humanized technical name.
	 *
	 * @param string $name technical tool name
	 */
	public static function title(string $name): string {
		return self::known($name) ?? ToolPresentation::humanized($name);
	}

	/**
	 * Title of a tool this version still has.
	 *
	 * @param string $name technical tool name
	 * @return string|null title in the language of the current user, or null for a name without one
	 */
	public static function known(string $name): ?string {
		// One literal per call: the translation tool extracts the source texts from here.
		return match ($name) {
			// Diagnostics
			'mcp_status' => Translator::t('Check MCP status'),
			'mcp_guide' => Translator::t('Tool guide'),
			// Files
			'files_list' => Translator::t('List files'),
			'files_search' => Translator::t('Search files'),
			'files_read' => Translator::t('Read file'),
			'files_edit' => Translator::t('Edit file'),
			'files_tree' => Translator::t('View folder tree'),
			'files_mkdir' => Translator::t('Create folder'),
			'files_copy' => Translator::t('Copy file'),
			'files_delete' => Translator::t('Delete file or folder'),
			'files_move' => Translator::t('Move file'),
			'files_move_batch' => Translator::t('Move files in bulk'),
			'files_undo_batch' => Translator::t('Undo bulk operation'),
			'files_replace' => Translator::t('Replace part of a file'),
			'files_checkout' => Translator::t('Download file for local editing'),
			'files_upload' => Translator::t('Upload new file'),
			'files_create' => Translator::t('Create text file'),
			'files_versions_list' => Translator::t('List file versions'),
			'files_read_comments' => Translator::t('Read file comments'),
			'files_add_comment' => Translator::t('Add file comment'),
			'files_version_read' => Translator::t('Read file version'),
			'files_version_restore' => Translator::t('Restore file version'),
			'files_list_tags' => Translator::t('List file tags'),
			'files_set_tag' => Translator::t('Add or remove a file tag'),
			'files_list_visible_tags' => Translator::t('List visible tags'),
			'files_search_by_tag' => Translator::t('Search files by tag'),
			'files_list_favorites' => Translator::t('List favorite files'),
			'files_set_favorite' => Translator::t('Set file favorite'),
			'files_hash' => Translator::t('Hash file'),
			'files_office_docx_replace' => Translator::t('Replace DOCX text'),
			'files_office_pptx_replace' => Translator::t('Replace text in PowerPoint presentation'),
			'files_office_xlsx_set_cells' => Translator::t('Edit spreadsheet cells'),
			'files_import_attachment' => Translator::t('Save chat attachment'),
			'files_replace_with_attachment' => Translator::t('Replace file with chat attachment'),
			'files_upload_base64' => Translator::t('Save file sent in the chat'),
			'files_replace_base64' => Translator::t('Replace file with content sent in the chat'),
			'files_download' => Translator::t('Download file into the chat'),
			'files_image_view' => Translator::t('View image'),
			'files_images_view' => Translator::t('View several images'),
			'files_image_search' => Translator::t('Search images'),
			'files_list_shares' => Translator::t('List shares'),
			'files_share' => Translator::t('Share file or folder'),
			'files_unshare' => Translator::t('Stop sharing file or folder'),
			// Notes
			'notes_list' => Translator::t('List notes'),
			'notes_search' => Translator::t('Search notes'),
			'notes_read' => Translator::t('Read note'),
			'notes_create' => Translator::t('Create note'),
			'notes_edit' => Translator::t('Edit note'),
			'notes_move' => Translator::t('Move note'),
			'notes_delete' => Translator::t('Delete note'),
			// Calendar
			'calendar_list_calendars' => Translator::t('List calendars'),
			'calendar_list_events' => Translator::t('List events'),
			'calendar_check_availability' => Translator::t('Check availability'),
			'calendar_suggest_times' => Translator::t('Suggest meeting times'),
			'calendar_create_event' => Translator::t('Create event'),
			'calendar_update_event' => Translator::t('Edit event'),
			'calendar_move_event' => Translator::t('Move event to another calendar'),
			'calendar_transfer_event' => Translator::t('Transfer event to another person\'s calendar'),
			'calendar_delete_event' => Translator::t('Delete event'),
			'calendar_cancel_occurrence' => Translator::t('Cancel occurrence'),
			// Contacts
			'contacts_list_addressbooks' => Translator::t('List address books'),
			'contacts_search_contacts' => Translator::t('Search contacts'),
			'contacts_read_contact' => Translator::t('Read contact'),
			'contacts_create_contact' => Translator::t('Create contact'),
			'contacts_edit_contact' => Translator::t('Edit contact'),
			'contacts_delete_contact' => Translator::t('Delete contact'),
			'contacts_move_contact' => Translator::t('Move contact to another address book'),
			'contacts_import_contact' => Translator::t('Import contact from a vCard'),
			'contacts_export_address_book' => Translator::t('Export address book'),
			'contacts_format_phone' => Translator::t('Format phone number'),
			// Tasks
			'tasks_list_calendars' => Translator::t('List task calendars'),
			'tasks_list_tasks' => Translator::t('List tasks'),
			'tasks_read_task' => Translator::t('Read task'),
			'tasks_create_task' => Translator::t('Create task'),
			'tasks_edit_task' => Translator::t('Edit task'),
			'tasks_complete_task' => Translator::t('Complete task'),
			'tasks_delete_task' => Translator::t('Delete task'),
			// Deck
			'deck_list_boards' => Translator::t('List Deck boards'),
			'deck_list_stacks' => Translator::t('List Deck lists'),
			'deck_create_label' => Translator::t('Create Deck label'),
			'deck_list_comments' => Translator::t('List Deck card comments'),
			'deck_create_comment' => Translator::t('Post Deck card comment'),
			'deck_edit_comment' => Translator::t('Edit Deck card comment'),
			'deck_delete_comment' => Translator::t('Delete Deck card comment'),
			'deck_list_archived' => Translator::t('List archived Deck cards'),
			'deck_list_deleted' => Translator::t('List deleted Deck items'),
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
			// Talk
			'talk_list_conversations' => Translator::t('List Talk conversations'),
			'talk_list_unread' => Translator::t('List unread Talk conversations'),
			'talk_read_messages' => Translator::t('Read Talk messages'),
			'talk_read_unread' => Translator::t('Read unread Talk messages'),
			'talk_resolve_file_conversation' => Translator::t('Find the Talk conversation of a file'),
			'talk_reply' => Translator::t('Reply in Talk'),
			'talk_attach_file' => Translator::t('Attach file in Talk'),
			'talk_quote_file' => Translator::t('Quote file in Talk'),
			'talk_message_user' => Translator::t('Direct message in Talk'),
			'talk_send_batch' => Translator::t('Send batch in Talk'),
			'talk_create_group' => Translator::t('Create group in Talk'),
			'talk_initialize_file_conversation' => Translator::t('Start the Talk conversation of a file'),
			'talk_join_file_conversation' => Translator::t('Join the Talk conversation of a file'),
			// People
			'users_search' => Translator::t('Search people'),
			// Logs
			'logs_list' => Translator::t('Read server log'),
			'logs_analyze' => Translator::t('Analyze server log'),
			// Mail
			'mail_list_accounts' => Translator::t('List mail accounts'),
			'mail_list_mailboxes' => Translator::t('List mail folders'),
			'mail_list_messages' => Translator::t('List mail messages'),
			'mail_search_messages' => Translator::t('Search mail messages'),
			'mail_read_message' => Translator::t('Read a mail message'),
			'mail_read_thread' => Translator::t('Read a mail conversation'),
			'mail_read_attachment' => Translator::t('Read a mail attachment'),
			'mail_set_flags' => Translator::t('Mark a mail message read or flagged'),
			'mail_move_message' => Translator::t('Move a mail message to another folder'),
			'mail_create_draft' => Translator::t('Create a mail draft'),
			'mail_send_message' => Translator::t('Send a mail message'),
			'mail_save_attachment' => Translator::t('Save a mail attachment to Files'),
			'mail_reply_message' => Translator::t('Reply to a mail message'),
			'mail_list_tags' => Translator::t('List Mail tags'),
			'mail_set_tags' => Translator::t('Change Mail tags'),
			// Forms
			'forms_list_forms' => Translator::t('List forms'),
			'forms_read_form' => Translator::t('Read form'),
			'forms_list_submissions' => Translator::t('List form submissions'),
			'forms_read_submission' => Translator::t('Read form submission'),
			'forms_summarize_submissions' => Translator::t('Summarize form responses'),
			'forms_export_submissions' => Translator::t('Export form responses'),
			'forms_create_form' => Translator::t('Create a form'),
			'forms_configure' => Translator::t('Configure form'),
			'forms_set_state' => Translator::t('Set form state'),
			'forms_create_link' => Translator::t('Create public form link'),
			'forms_revoke_link' => Translator::t('Revoke public form link'),
			'forms_list_shares' => Translator::t('List form shares'),
			'forms_share' => Translator::t('Share form'),
			'forms_update_share' => Translator::t('Update form share'),
			'forms_unshare' => Translator::t('Remove form share'),
			'forms_set_instance_access' => Translator::t('Set form instance access'),
			'forms_set_confirmation_email' => Translator::t('Set form confirmation email'),
			'forms_update_question' => Translator::t('Edit a form question'),
			'forms_update_option' => Translator::t('Edit a form option'),
			'forms_add_question' => Translator::t('Add a form question'),
			'forms_reorder_questions' => Translator::t('Reorder form questions'),
			'forms_add_option' => Translator::t('Add form options'),
			'forms_reorder_options' => Translator::t('Reorder form options'),
			'forms_delete_question' => Translator::t('Delete a form question'),
			'forms_delete_option' => Translator::t('Delete a form option'),
			'forms_change_question_type' => Translator::t('Change a form question type'),
			// Polls
			'polls_list_polls' => Translator::t('List polls'),
			'polls_read_poll' => Translator::t('Read poll'),
			'polls_list_votes' => Translator::t('Read poll votes'),
			'polls_read_results' => Translator::t('Read poll results'),
			'polls_list_links' => Translator::t('Read existing poll links'),
			'polls_create_poll' => Translator::t('Create a private poll'),
			'polls_update_poll' => Translator::t('Configure a poll'),
			'polls_set_poll_state' => Translator::t('Change poll state'),
			'polls_add_option' => Translator::t('Add a poll option'),
			'polls_update_option' => Translator::t('Edit a poll option'),
			'polls_reorder_options' => Translator::t('Reorder poll options'),
			'polls_remove_option' => Translator::t('Remove a poll option'),
			'polls_restore_option' => Translator::t('Restore a poll option'),
			'polls_add_share' => Translator::t('Share a poll'),
			'polls_update_share' => Translator::t('Change poll sharing'),
			'polls_invite_share' => Translator::t('Invite a poll recipient'),
			// Collectives
			'collectives_list' => Translator::t('List collectives'),
			'collectives_pages' => Translator::t('List collective pages'),
			'collectives_read' => Translator::t('Read collective page'),
			'collectives_search' => Translator::t('Search collective pages'),
			'collectives_create' => Translator::t('Create collective page'),
			'collectives_edit' => Translator::t('Edit collective page'),
			'collectives_move' => Translator::t('Move collective page'),
			'collectives_create_collective' => Translator::t('Create collective'),
			'collectives_list_members' => Translator::t('List collective members'),
			'collectives_add_member' => Translator::t('Add collective member'),
			'collectives_set_member_level' => Translator::t('Change collective member level'),
			'collectives_remove_member' => Translator::t('Remove collective member'),
			'collectives_attach_file' => Translator::t('Attach file to collective page'),
			'collectives_attach_files' => Translator::t('Attach files to collective page'),
			// Tables
			'tables_list_tables' => Translator::t('List tables'),
			'tables_list_views' => Translator::t('List table views'),
			'tables_list_columns' => Translator::t('List table columns'),
			'tables_list_rows' => Translator::t('List table rows'),
			'tables_create_row' => Translator::t('Create table row'),
			'tables_create_rows' => Translator::t('Create table rows'),
			'tables_update_row' => Translator::t('Update table row'),
			'tables_create_table' => Translator::t('Create table'),
			'tables_update_table' => Translator::t('Update table'),
			'tables_create_column' => Translator::t('Create table column'),
			'tables_update_column' => Translator::t('Update table column'),
			'tables_create_view' => Translator::t('Create table view'),
			'tables_update_view' => Translator::t('Update table view'),
			'tables_share_node' => Translator::t('Share table or view'),
			'tables_unshare_node' => Translator::t('Revoke table or view share'),
			// Activity
			'activity_list_events' => Translator::t('List own activity'),
			'notifications_list' => Translator::t('List own notifications'),
			'notifications_dismiss' => Translator::t('Dismiss own notification'),
			'notifications_send' => Translator::t('Send notification to yourself'),
			// Availability
			'availability_read_absence' => Translator::t('Read own absence'),
			// Status
			'status_read_own' => Translator::t('Read own status'),
			'status_set_type' => Translator::t('Set own status type'),
			'status_set_message' => Translator::t('Set own status message'),
			'availability_set_absence' => Translator::t('Set own absence'),
			// News
			'news_list_feeds' => Translator::t('List News feeds'),
			'news_list_items' => Translator::t('List News items'),
			'news_read_item' => Translator::t('Read News article'),
			// Routines
			'routines_create_meeting' => Translator::t('Create meeting'),
			'routines_create_mail_card' => Translator::t('Create card from email'),
			'routines_prepare_meeting' => Translator::t('Prepare meeting'),
			'routines_my_day' => Translator::t('My day'),
			'mail_send_draft' => Translator::t('Send a mail draft'),
			default => null,
		};
	}
}
