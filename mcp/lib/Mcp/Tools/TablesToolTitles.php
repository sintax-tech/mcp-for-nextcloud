<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\L10n\Translator;

/** Translated titles keyed by the Tables tool names. */
final class TablesToolTitles {
	/** Static title map. */
	private function __construct() {}

	/** @param string $name exact tool name @return string|null title in the language of the current user, or null for a name without one */
	public static function known(string $name): ?string {
		// One literal per call: the translation tool extracts the source texts from here.
		return match ($name) {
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
			'tables_delete_row' => Translator::t('Delete table row'),
			'tables_delete_view' => Translator::t('Delete table view'),
			'tables_list_shares' => Translator::t('List table or view shares'),
			'tables_update_share' => Translator::t('Update table or view share'),
			'tables_list_applications' => Translator::t('List Tables applications'),
			'tables_read_application' => Translator::t('Read a Tables application'),
			'tables_create_application' => Translator::t('Create a Tables application'),
			'tables_update_application' => Translator::t('Update a Tables application'),
			'tables_set_application_items' => Translator::t('Change Tables application items'),
			'tables_list_relation_targets' => Translator::t('List relation targets'),
			'tables_import_file' => Translator::t('Import file into table'),
			default => null,
		};
	}
}
