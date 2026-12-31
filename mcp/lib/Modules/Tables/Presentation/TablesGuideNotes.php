<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Guide\ToolGuideNote;

/** The behavior notes published alongside the Tables tools. */
final class TablesGuideNotes {
	/** Prevents construction of the static guide. */
	private function __construct() {
	}

	/** @return list<string|ToolGuideNote> the module notes, in published order */
	public static function notes(): array {
		return [...TablesMessages::GUIDE_NOTES, RowsMessages::GUIDE_NOTE, RowWriteMessages::GUIDE_NOTE,
			new ToolGuideNote(['tables_create_rows'], RowBatchMessages::GUIDE_NOTE),
			new ToolGuideNote(['tables_delete_row', 'tables_delete_view'], DeletionMessages::GUIDE_NOTE),
			new ToolGuideNote([ApplicationSchema::LIST, ApplicationSchema::READ], 'On Tables 2.5.0, list and read applications and their visible tables and views. Lists use limit and offset.'),
			new ToolGuideNote(ApplicationSchema::WRITES, 'On Tables 2.5.0, create applications, change metadata without reordering items, or add, remove and set item permissions. Review the audience and confirm shared changes separately. Read is always included in item grants. Removing an item ends that route to it without deleting the table or view.'),
			new ToolGuideNote([ApplicationSchema::LIST, ApplicationSchema::READ, ApplicationSchema::ITEMS], Translator::t('A missing table or view is marked unavailable. An application manager can remove that item through the reviewed plan.')),
			new ToolGuideNote(ApplicationSchema::WRITES, ApplicationMessages::ownerAccess() . ' ' . ApplicationMessages::directAccess()),
			new ToolGuideNote(['tables_list_relation_targets'], RelationMessages::GUIDE_NOTE),
			'Tables 2.5.0 supports schema, sharing, deletion and import tools; the import needs Tables 2.4.0 or 2.5.0. For an unsupported Tables version, the admin access inspector lists the versions supported on this server.',
			new ToolGuideNote(['tables_list_shares'], 'List the direct recipients and applications visible to you on one table or view with tables.share. Only managers can check whether a public link exists.'),
			new ToolGuideNote(['tables_update_share'], 'Update an existing local user or group share by ID. Send only the permission bits that should change. The plan shows the stored bits and the access they imply for that share. An increase or a change on another owner\'s table needs confirm_shared. Every change needs the approved plan_state.'),
			new ToolGuideNote(['tables_import_file'], ImportMessages::GUIDE_NOTE),
		];
	}
}
