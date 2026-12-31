<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

/** Keeps the legacy operation matrix, allowing only the approved changes from 1.2.2 through 1.8.0.
 *
 * NW-62 introduces news_list_items with cursor, replacing the prerelease offset argument before 1.7.0.
 * It uses the same denied-by-default news.read grant. NewsCatalogTest checks the released schema.
 */
final class LegacyCatalogContract {
	/** @var list<string> AP-3 adds these optional arguments to files_list in 1.7.0. */
	public const FILES_LIST_1_7_0 = ['limit', 'offset'];

	/** @var list<string> PR-102 adds these opt-in pagination arguments under the existing files.read grant. */
	public const FILES_READ_1_8_0 = ['offset', 'limit', 'expected_etag'];

	/** @var array<string,list<string>> FX-94 (#94) adds this optional argument: the approval of a plan that checked a folder. */
	public const FILES_FOLDER_MOVE_ARGUMENTS_1_8_0 = ['files_move' => ['plan_state'], 'files_move_batch' => ['plan_state'], 'files_undo_batch' => ['plan_state']];

	/** @var list<string> ML-83 adds this optional argument to mail_read_message in 1.7.1. */
	public const MAIL_READ_MESSAGE_1_7_1 = ['links'];

	/** @var list<string> SC-93 (#93) removes the subscription feed URL from calendar_list_calendars in 1.7.2; it can hold a secret token. */
	public const CALENDAR_LIST_CALENDARS_REMOVED_1_7_2 = ['source'];

	/** @var array<string,string> CA-1 adds a page attachment tool under the existing Collectives edit operation. */
	public const COLLECTIVES_TOOLS_1_7_2 = ['collectives_attach_file' => 'edit'];

	/** @var array<string,string> LT-3 adds attaching a list of files to one page under the existing Collectives edit operation; no new grant cell. */
	public const COLLECTIVES_TOOLS_1_8_0 = ['collectives_attach_files' => 'edit'];

	/** @var array<string,string> LT-4 adds creating a list of rows in one table or view under the existing Tables create operation; no new grant cell. */
	public const TABLES_TOOLS_1_8_0 = ['tables_create_rows' => 'create'];

	/** @var array<string,string> TB-49f (#49) adds application reads and the opt-in apps writes. */
	public const TABLES_APPLICATION_TOOLS_1_8_0 = ['tables_list_applications' => 'read', 'tables_read_application' => 'read',
		'tables_create_application' => 'apps', 'tables_update_application' => 'apps', 'tables_set_application_items' => 'apps'];

	/** @var array<string,string> Destructive Tables tools added in 1.8.0. */
	public const TABLES_DELETE_TOOLS_1_8_0 = ['tables_delete_row' => 'delete', 'tables_delete_view' => 'delete'];

	/** Direct share tools added in 1.8.0, under the existing share grant. */
	public const TABLES_SHARE_TOOLS_1_8_0 = ['tables_list_shares' => 'read', 'tables_update_share' => 'share'];

	/** @var array<string,string> TB-49d (#49) adds listing the targets of a relation column under the existing read operation, which also requires schema; no new grant cell. */
	public const TABLES_RELATION_TOOLS_1_8_0 = ['tables_list_relation_targets' => 'read'];

	/** @var array<string,list<string>> TB-49d (#49) optional arguments; those of tables_update_column are fields of patch. */
	public const TABLES_COLUMN_ARGUMENTS_1_8_0 = ['tables_create_column' => ['technical_name', 'relation'], 'tables_update_column' => ['technical_name', 'relation_label_column_id']];

	/** Importing a CSV or XLSX file into a table, under its own grant, added in 1.8.0. */
	public const TABLES_IMPORT_TOOLS_1_8_0 = ['tables_import_file' => 'import_file'];

	/** @var list<string> TB-49b (#49) adds this optional argument to tables_list_rows. */
	public const TABLES_LIST_ROWS_1_8_0 = ['include_total'];

	/** @var array<string,string> LT-5 adds marking a list of messages of one folder under the existing Mail flags operation; no new grant cell. */
	public const MAIL_TOOLS_1_8_0 = ['mail_set_flags_batch' => 'flags', 'mail_sync' => 'read'];

	/** @var array<string,list<string>> Mail freshness, draft alias and threaded draft additions. */
	public const MAIL_ARGUMENTS_1_8_0 = ['mail_list_mailboxes' => ['sync_before', 'live'], 'mail_list_messages' => ['sync_before', 'live'],
		'mail_search_messages' => ['sync_before', 'live'], 'mail_send_draft' => ['message_id'],
		'mail_create_draft' => ['reply_to_message_id', 'reply_all']];

	/** @var array<string,string> CT-82 (#82) adds moving a contact under the existing edit operation, which also requires create. */
	public const CONTACTS_TOOLS_1_8_0 = ['contacts_move_contact' => 'edit'];

	/** @var array<string,string> CT-84 (#84) adds importing one vCard, with the existing create operation for a new contact and edit for an existing one, and exporting a book. */
	public const CONTACTS_VCARD_TOOLS_1_8_0 = ['contacts_import_contact' => 'edit', 'contacts_export_address_book' => 'read'];

	/** @var array<string,string> CT-8X (#82) adds converting a phone number to E.164 under the existing read operation; no new grant cell. */
	public const CONTACTS_PHONE_TOOLS_1_8_0 = ['contacts_format_phone' => 'read'];

	/** @var array<string,string> FM-48c form settings additions. */
	public const FORMS_TOOLS_1_8_0 = ['forms_configure' => 'settings', 'forms_set_state' => 'settings', 'forms_set_confirmation_email' => 'settings'];

	/** @var array<string,string> FM-48e tools and their actual operation annotations. */
	public const FORMS_SHARE_TOOLS_1_8_0 = ['forms_list_shares' => 'read', 'forms_share' => 'share',
		'forms_update_share' => 'share', 'forms_unshare' => 'share', 'forms_set_instance_access' => 'share'];

	/** @var array<string,string> FM-48g tools and their operation annotations. */
	public const FORMS_ANALYSIS_TOOLS_1_8_0 = ['forms_summarize_submissions' => 'read', 'forms_export_submissions' => 'results'];

	/** @var array<string,list<string>> FM-48g optional arguments. */
	public const FORMS_ANALYSIS_ARGUMENTS_1_8_0 = ['forms_list_submissions' => ['query'], 'forms_export_submissions' => ['name']];

	/** @var array<string,string> FM-48d native clones and their operation annotations. */
	public const FORMS_CLONE_TOOLS_1_8_0 = ['forms_clone_form' => 'create', 'forms_clone_question' => 'edit'];

	/** Approved owner-only deletion tool in 1.8.0. */
	public const FORMS_DELETE_TOOLS_1_8_0 = ['forms_delete_form' => 'delete'];

	/** @var array<string,string> FM-48f independent public-link writes. */
	public const FORMS_LINK_TOOLS_1_8_0 = ['forms_create_link' => 'link', 'forms_revoke_link' => 'link'];

	/** @var list<string> CT-82 (#82) adds these optional arguments to contacts_create_contact and contacts_edit_contact in 1.8.0. */
	public const CONTACTS_FIELDS_1_8_0 = ['addresses', 'birthday', 'structured_name'];

	/** @var array<string,string> DK-47 adds comment changes and DK-47b adds board membership tools. */
	public const DECK_TOOLS_1_8_0 = ['deck_edit_comment' => 'comments.write', 'deck_delete_comment' => 'comments.write',
		'deck_list_members' => 'read', 'deck_add_member' => 'share', 'deck_set_member_permissions' => 'share', 'deck_remove_member' => 'share',
		'deck_list_archived' => 'read', 'deck_list_deleted' => 'read', 'deck_restore_item' => 'delete',
		'deck_edit_board' => 'boards', 'deck_set_board_archived' => 'boards', 'deck_edit_stack' => 'boards', 'deck_reorder_stacks' => 'boards',
		'deck_clone_board' => 'create', 'deck_compare_labels' => 'read', 'deck_align_labels' => 'labels'];

	/** @var array<string,string> BT-85 (#85) adds file transfer inside the call under the existing Files operations; no new grant cell. */
	public const FILES_TOOLS_1_8_0 = ['files_upload_base64' => 'create', 'files_replace_base64' => 'edit', 'files_download' => 'read'];

	/** @var list<string> #91 adds a folder, a name match and pages to files_search; the call with only a query keeps its meaning. */
	public const FILES_SEARCH_1_8_0 = ['path', 'match', 'cursor'];

	/** @var list<string> #91 adds the explicit content search to the modes of files_search. */
	public const FILES_SEARCH_MODES_1_8_0 = ['content'];

	/**
	 * @param array<string, list<string>> $baseline catalog actually read from the released 1.0.8 code
	 * @param array<string, list<string>> $current candidate catalog
	 * @return array<string, list<string>> unchanged baseline operation matrix for before/after comparisons
	 * @throws \UnexpectedValueException on removal, changed operations or an unrecognized addition
	 */
	public static function baseline(array $baseline, array $current): array {
		$expected = $baseline;
		$expected['files'][] = 'delete';
		$expected += [
			'mail' => ['read', 'read_attachments', 'save_attachments', 'flags', 'move', 'draft', 'send'],
			'tables' => ['read', 'create', 'edit', 'schema', 'share', 'delete', 'apps', 'import_file'],
			'forms' => ['read', 'results', 'create', 'edit', 'settings', 'share', 'link', 'delete'],
			'polls' => ['read', 'results', 'links', 'create', 'configure', 'options', 'options.remove', 'share', 'invite'],
			// C01–C04: each reviewed operation is explicit and every write starts denied.
			'collectives' => ['read', 'create', 'edit', 'move', 'collective.create', 'members'],
		];
		$expected = RoutineCatalogAdditions::catalog($expected);
		if (RoutineCatalogAdditions::overlaps($baseline) || array_intersect(['mail', 'tables', 'forms', 'polls', 'collectives'], array_keys($baseline)) !== []
			|| in_array('delete', $baseline['files'], true) || $current !== $expected) {
			throw new \UnexpectedValueException('Legacy catalog changed beyond the documented 1.2.2 and approved 1.3.0 F00, Collectives C01–C04 and denied 1.4.0 through 1.8.0 opt-in additions');
		}
		return $baseline;
	}

	/**
	 * @param array<string, array<string, mixed>> $answers branch observations over the complete legacy matrix
	 * @return array<string, array<string, mixed>> all legacy observations unchanged after checking every newly introduced matrix cell
	 * @throws \UnexpectedValueException if any new operation has an unexpected default
	 */
	public static function answers(array $answers): array {
		foreach ($answers as &$state) {
			foreach ($state['matrix'] as &$row) {
				$row['grants'] = RoutineCatalogAdditions::previous($row['grants']);
				if (($row['grants']['files']['delete'] ?? null) !== false) {
					throw new \UnexpectedValueException('Unexpected files.delete default in the legacy matrix');
				}
				unset($row['grants']['files']['delete']);
				foreach ([
					'mail' => ['read' => false, 'read_attachments' => false, 'save_attachments' => false, 'flags' => false, 'move' => false, 'draft' => false, 'send' => false],
					'tables' => ['read' => true, 'create' => false, 'edit' => false, 'schema' => false, 'share' => false, 'delete' => false, 'apps' => false, 'import_file' => false],
					'forms' => ['read' => true, 'results' => false, 'create' => false, 'edit' => false, 'settings' => false, 'share' => false, 'link' => false, 'delete' => false],
					'polls' => ['read' => true, 'results' => false, 'links' => false, 'create' => false, 'configure' => false, 'options' => false, 'options.remove' => false, 'share' => false, 'invite' => false],
					'collectives' => ['read' => true, 'create' => false, 'edit' => false, 'move' => false, 'collective.create' => false, 'members' => false],
				] as $module => $defaults) {
					if (($row['grants'][$module] ?? null) !== $defaults) {
						throw new \UnexpectedValueException("Unexpected $module defaults in the legacy matrix");
					}
					unset($row['grants'][$module]);
				}
			}
			unset($row);
		}
		unset($state);
		return $answers;
	}
}
