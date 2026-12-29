<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * The native members the two deletions call, with the one signature every proven Tables version from 2.2.2 to 2.5.0 has.
 * Kept apart from the schema surface, so a change here only hides the deletions. Tables 1.0.10 has another
 * RowService::delete(), without the table, and stays closed.
 */
final class DeletionApiShape {
	private const ROWS = 'OCA\\Tables\\Service\\RowService';
	private const VIEWS = 'OCA\\Tables\\Service\\ViewService';
	private const PERMISSIONS = 'OCA\\Tables\\Service\\PermissionsService';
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
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}
}
