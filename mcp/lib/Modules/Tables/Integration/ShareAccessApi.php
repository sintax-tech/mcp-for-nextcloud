<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** Native surfaces and source pins verified against the official Tables 2.5.0 archive. */
final class ShareAccessApi {
	/** Direct share directory. */
	public const LIST = 'tables.share_list_api';
	/** Direct share permission updates. */
	public const UPDATE = 'tables.share_update_api';
	/** Exact release audited for these two tools. */
	public const VERSION = '2.5.0';

	private const SHARES = 'OCA\\Tables\\Service\\ShareService';
	private const PERMISSIONS = 'OCA\\Tables\\Service\\PermissionsService';
	private const CONTEXTS = 'OCA\\Tables\\Service\\ContextService';
	private const SHARE = 'OCA\\Tables\\Db\\Share';
	private const ID = ['name' => 'id', 'type' => 'int', 'optional' => false];
	private const USER = ['name' => 'userId', 'type' => '?string', 'optional' => true];
	private const DIGESTS = [
		self::SHARES => '07e57c01882c1dbf8ba93eaa951e5e177ab09233b22d6acf2624791aad0e94ee',
		self::PERMISSIONS => 'cae29a5bf0ed220b290bc141d07443d49bc66d228626a82001919b0a5593c204',
		self::CONTEXTS => '259aefc07b40884362d4e58f902db407bec25c58d9bfd1f13ed25b899cf6c31e',
		self::SHARE => 'e931d68b4715252d243f65f4abbfa7141a0a6d22858d139f5e16f9f1b8971ee0',
	];

	/** @param string $key Requested capability. @return list<array<int,mixed>> Consumed native signatures. */
	public static function members(string $key): array {
		if ($key === self::UPDATE) {
			return [
				[self::SHARES, 'find', [self::ID], self::SHARE],
				[self::SHARES, 'updatePermission', [self::ID, ['name' => 'permissions', 'type' => 'array', 'optional' => false]], self::SHARE],
				[self::SHARES, 'findAll', [['name' => 'nodeType', 'type' => 'string', 'optional' => false],
					['name' => 'nodeId', 'type' => 'int', 'optional' => false], self::USER, ['name' => 'enhanceShares', 'type' => 'bool', 'optional' => true]], 'array'],
			];
		}
		return [
			[self::SHARES, 'findAll', [['name' => 'nodeType', 'type' => 'string', 'optional' => false],
				['name' => 'nodeId', 'type' => 'int', 'optional' => false], self::USER, ['name' => 'enhanceShares', 'type' => 'bool', 'optional' => true]], 'array'],
			[self::PERMISSIONS, 'canReadShare', [['name' => 'share', 'type' => self::SHARE, 'optional' => false], self::USER], 'bool'],
			[self::PERMISSIONS, 'canManageElementById', [['name' => 'elementId', 'type' => 'int', 'optional' => false],
				['name' => 'nodeType', 'type' => 'string', 'optional' => true], self::USER], 'bool'],
			[self::CONTEXTS, 'findAll', [['name' => 'userId', 'type' => '?string', 'optional' => false]], 'array'],
		];
	}

	/** @param string $key Capability tested. @return bool Native files match the pinned release. */
	public static function pinned(string $key): bool {
		$digests = self::DIGESTS;
		if ($key === self::UPDATE) unset($digests[self::CONTEXTS]);
		foreach ($digests as $class => $hash) {
			if (!class_exists($class)) return false;
			$file = (new \ReflectionClass($class))->getFileName();
			if ($file === false || !is_readable($file) || hash_file('sha256', $file) !== $hash) return false;
		}
		return true;
	}
}
