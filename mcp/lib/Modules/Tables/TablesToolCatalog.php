<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables;

use OCA\Mcp\Modules\Tables\Tools\ListTables;
use OCA\Mcp\Modules\Tables\Tools\ListViews;
use OCA\Mcp\Modules\Tables\Tools\ListColumns;
use OCA\Mcp\Modules\Tables\Tools\ListRows;
use OCA\Mcp\Modules\Tables\Tools\CreateRow;
use OCA\Mcp\Modules\Tables\Tools\UpdateRow;
use OCA\Mcp\Modules\Tables\Tools\CreateTable;
use OCA\Mcp\Modules\Tables\Tools\UpdateTable;
use OCA\Mcp\Modules\Tables\Tools\CreateColumn;
use OCA\Mcp\Modules\Tables\Tools\UpdateColumn;
use OCA\Mcp\Modules\Tables\Tools\CreateView;
use OCA\Mcp\Modules\Tables\Tools\UpdateView;
use OCA\Mcp\Modules\Tables\Tools\ShareNode;
use OCA\Mcp\Modules\Tables\Tools\{ListShares, UpdateShare};
use OCA\Mcp\Modules\Tables\Tools\UnshareNode;
use OCA\Mcp\Modules\Tables\Tools\CreateRows;
use OCA\Mcp\Modules\Tables\Tools\{CreateApplication, DeleteRow, DeleteView, ImportFile, ListApplications, ListRelationTargets, ReadApplication, SetApplicationItems, UpdateApplication};

/** The Tables tools in their published order. */
final class TablesToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> ordered published tools */
	public const TOOLS = [
		ListTables::class,
		ListViews::class,
		ListColumns::class,
		ListRows::class,
		CreateRow::class,
		UpdateRow::class,
		CreateTable::class,
		UpdateTable::class,
		CreateColumn::class,
		UpdateColumn::class,
		CreateView::class,
		UpdateView::class,
		ShareNode::class,
		UnshareNode::class,
		CreateRows::class,
		DeleteRow::class,
		DeleteView::class,
		ListShares::class,
		UpdateShare::class,
		ListApplications::class,
		ReadApplication::class,
		CreateApplication::class,
		UpdateApplication::class,
		SetApplicationItems::class,
		ListRelationTargets::class,
		ImportFile::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'tables_create_row' => [['kind' => 'view', 'id' => 'target.viewId'], ['kind' => 'table', 'id' => 'target.tableId']],
		'tables_update_row' => [['kind' => 'view', 'id' => 'target.viewId'], ['kind' => 'table', 'id' => 'target.tableId']],
		'tables_create_table' => [['kind' => 'table', 'id' => 'observed.id']],
		'tables_update_table' => [['kind' => 'table', 'id' => 'observed.id']],
		'tables_create_column' => [['kind' => 'table', 'id' => 'observed.tableId']],
		'tables_update_column' => [['kind' => 'table', 'id' => 'observed.tableId']],
		'tables_create_view' => [['kind' => 'view', 'id' => 'observed.id']],
		'tables_update_view' => [['kind' => 'view', 'id' => 'observed.id']],
		'tables_share_node' => false,
		'tables_unshare_node' => false,
		'tables_create_rows' => [['kind' => 'view', 'id' => 'target.viewId'], ['kind' => 'table', 'id' => 'target.tableId']],
		'tables_delete_row' => false,
		'tables_delete_view' => false,
		'tables_update_share' => false,
		'tables_create_application' => [['kind' => 'application', 'id' => 'application.id']],
		'tables_update_application' => [['kind' => 'application', 'id' => 'application.id']],
		'tables_set_application_items' => [['kind' => 'application', 'id' => 'application.id']],
		'tables_import_file' => [['kind' => 'table', 'id' => 'target.tableId']],
	];

	/** Prevents construction of this ordered catalog. */
	private function __construct() {
	}
}
