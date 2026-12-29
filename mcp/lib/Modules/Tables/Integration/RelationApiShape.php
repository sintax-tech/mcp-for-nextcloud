<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * What a relation column needs beyond the schema surface. Tables 2.4.0 is the first version that checks, when the column is
 * saved, that its author reads the target, and that reads the labels as that author; before it the target was stored unchecked.
 */
final class RelationApiShape {
	/** Only profile with that check, shared by Tables 2.4.0 and 2.5.0. */
	public const PROFILE = '2.4.0';

	/** The versions of that profile. */
	public const VERSIONS = ['2.4.0', '2.5.0'];

	private const PERMISSIONS = 'OCA\\Tables\\Service\\PermissionsService';
	private const USER = ['name' => 'userId', 'type' => '?string', 'optional' => true];

	/** @var list<array{0:string, 1:string, 2:list<array{name:string, type:string, optional:bool}>, 3:string}> class, method, parameters and return type */
	public const MEMBERS = [
		[self::PERMISSIONS, 'canReadRelationTarget', [['name' => 'relationType', 'type' => 'string', 'optional' => false],
			['name' => 'targetId', 'type' => 'int', 'optional' => false], self::USER], 'bool'],
		[self::PERMISSIONS, 'canReadRowsByElementId', [['name' => 'elementId', 'type' => 'int', 'optional' => false],
			['name' => 'nodeType', 'type' => 'string', 'optional' => false], self::USER], 'bool'],
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}
}
