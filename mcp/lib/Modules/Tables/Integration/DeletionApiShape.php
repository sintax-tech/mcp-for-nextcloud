<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * The native members the two deletions and their plans call, with the one signature every proven Tables version from 2.2.2 to 2.5.0 has.
 * Kept apart from the schema surface, so a change here only hides the deletions. Tables 1.0.10 has another
 * RowService::delete(), without the table, and stays closed.
 */
final class DeletionApiShape {
	private const ROWS = 'OCA\\Tables\\Service\\RowService';
	private const VIEWS = 'OCA\\Tables\\Service\\ViewService';
	private const PERMISSIONS = 'OCA\\Tables\\Service\\PermissionsService';
	private const ID = ['name' => 'id', 'type' => 'int', 'optional' => false];
	private const USER = ['name' => 'userId', 'type' => '?string', 'optional' => true];

	/** @var list<array{0:string, 1:string, 2:list<array{name:string, type:string, optional:bool}>, 3:string}> class, method, parameters and return type */
	public const MEMBERS = [
		[self::ROWS, 'delete', [['name' => 'id', 'type' => 'int', 'optional' => false], ['name' => 'viewId', 'type' => '?int', 'optional' => false],
			['name' => 'userId', 'type' => 'string', 'optional' => false], ['name' => 'tableId', 'type' => '?int', 'optional' => true]], 'OCA\\Tables\\Db\\Row2'],
		[self::VIEWS, 'delete', [['name' => 'id', 'type' => 'int', 'optional' => false], self::USER], 'OCA\\Tables\\Db\\View'],
		[self::PERMISSIONS, 'canReadRowsByElementId', [['name' => 'elementId', 'type' => 'int', 'optional' => false],
			['name' => 'nodeType', 'type' => 'string', 'optional' => false], self::USER], 'bool'],
		[self::PERMISSIONS, 'canDeleteRowsByViewId', [['name' => 'viewId', 'type' => 'int', 'optional' => false], self::USER], 'bool'],
		[self::PERMISSIONS, 'canDeleteRowsByTableId', [['name' => 'tableId', 'type' => '?int', 'optional' => true], self::USER], 'bool'],
		[self::PERMISSIONS, 'canAccessView', [['name' => 'view', 'type' => 'OCA\\Tables\\Db\\View', 'optional' => false], self::USER], 'bool'],
		[self::PERMISSIONS, 'canManageView', [['name' => 'view', 'type' => 'OCA\\Tables\\Db\\View', 'optional' => false], self::USER], 'bool'],
		[self::PERMISSIONS, 'canManageTableById', [['name' => 'tableId', 'type' => 'int', 'optional' => false], self::USER], 'bool'],
		['OCA\\Tables\\Service\\ShareService', 'findAll', [['name' => 'nodeType', 'type' => 'string', 'optional' => false],
			['name' => 'nodeId', 'type' => 'int', 'optional' => false], self::USER, ['name' => 'enhanceShares', 'type' => 'bool', 'optional' => true]], 'array'],
		['OCA\\Tables\\Service\\ContextService', 'findAll', [['name' => 'userId', 'type' => '?string', 'optional' => false]], 'array'],
		['OCA\\Tables\\Db\\ContextNodeRelationMapper', 'getRelIdsForNode', [['name' => 'nodeId', 'type' => 'int', 'optional' => false], ['name' => 'nodeType', 'type' => 'int', 'optional' => false]], 'array'],
		// What the plans read before anything is deleted: the target, its columns, the whole row, and the relations that use it.
		['OCA\\Tables\\Db\\TableMapper', 'find', [self::ID], 'OCA\\Tables\\Db\\Table'],
		['OCA\\Tables\\Db\\ViewMapper', 'find', [self::ID], 'OCA\\Tables\\Db\\View'],
		['OCA\\Tables\\Db\\ViewMapper', 'findAll', [['name' => 'tableId', 'type' => '?int', 'optional' => true]], 'array'],
		['OCA\\Tables\\Db\\ColumnMapper', 'find', [self::ID], 'OCA\\Tables\\Db\\Column'],
		['OCA\\Tables\\Db\\ColumnMapper', 'findAll', [['name' => 'id', 'type' => 'array', 'optional' => false]], 'array'],
		['OCA\\Tables\\Db\\ColumnMapper', 'findAllByTable', [['name' => 'tableId', 'type' => 'int', 'optional' => false]], 'array'],
		['OCA\\Tables\\Db\\RowSleeveMapper', 'find', [self::ID], 'OCA\\Tables\\Db\\RowSleeve'],
		['OCA\\Tables\\Db\\Row2Mapper', 'findAll', [['name' => 'showColumnIds', 'type' => 'array', 'optional' => false], ['name' => 'tableId', 'type' => 'int', 'optional' => false],
			['name' => 'limit', 'type' => '?int', 'optional' => true], ['name' => 'offset', 'type' => '?int', 'optional' => true],
			['name' => 'filter', 'type' => '?array', 'optional' => true], ['name' => 'sort', 'type' => '?array', 'optional' => true], self::USER], 'array'],
		['OCA\\Tables\\Db\\View', 'getFilterArray', [], 'array'],
		['OCA\\Tables\\Db\\View', 'getColumnsSettingsArray', [], 'array'],
		['OCA\\Tables\\Db\\View', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Db\\Column', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Db\\Row2', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Db\\Share', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Service\\TableService', 'findAll', [self::USER, ['name' => 'skipTableEnhancement', 'type' => 'bool', 'optional' => true],
			['name' => 'skipSharedTables', 'type' => 'bool', 'optional' => true], ['name' => 'createTutorial', 'type' => 'bool', 'optional' => true]], 'array'],
		['OCA\\Tables\\Service\\TableService', 'find', [self::ID, ['name' => 'skipTableEnhancement', 'type' => 'bool', 'optional' => true], self::USER], 'OCA\\Tables\\Db\\Table'],
		[self::VIEWS, 'find', [self::ID, ['name' => 'skipEnhancement', 'type' => 'bool', 'optional' => true], self::USER], 'OCA\\Tables\\Db\\View'],
		['OCA\\Tables\\Service\\ColumnService', 'findAllByTable', [['name' => 'tableId', 'type' => 'int', 'optional' => false], self::USER,
			['name' => 'table', 'type' => '?OCA\\Tables\\Db\\Table', 'optional' => true]], 'array'],
		['OCA\\Tables\\Service\\ColumnService', 'findAllByView', [['name' => 'viewId', 'type' => 'int', 'optional' => false], self::USER], 'array'],
		[self::PERMISSIONS, 'canReadColumnsByTableId', [['name' => 'tableId', 'type' => 'int', 'optional' => false], self::USER], 'bool'],
		['OCA\\Tables\\Service\\ShareService', 'findViewsSharedWithMe', [self::USER], 'array'],
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}
}
