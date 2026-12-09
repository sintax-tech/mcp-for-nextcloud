<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Db;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCP\IDBConnection;
use UnexpectedValueException;

/** Reads personal scope modes together with the items of the same commit. */
final class ResourceScopeRows {
	public function __construct(private IDBConnection $db) {}

	/**
	 * @param string $uid Exact Nextcloud user ID.
	 * @param string|null $module Scoped module, or null for every module.
	 * @return array<string,array{policyRev:string, items:list<string>}> By module.
	 * @throws UnexpectedValueException When the user's saved scope is invalid.
	 */
	public function forUser(string $uid, ?string $module): array {
		$scopes = $this->read([$uid], $module)[$uid] ?? [];
		if ($scopes instanceof UnexpectedValueException) {
			throw $scopes;
		}
		return $scopes;
	}

	/**
	 * The modes of the requested users, optionally of one module, with their items, in one statement: two reads outside a
	 * transaction could pair a mode of one commit with the items of another. The join is by user only, so every item
	 * row of the user is verified, even one of another module or without a mode. A malformed row invalidates the
	 * affected user's scopes. Items without a mode still have no effect.
	 *
	 * @param list<string> $uids Up to 500 user IDs.
	 * @param string|null $module Scoped module, or null for every module.
	 * @return array<string,UnexpectedValueException|array<string,array{policyRev:string, items:list<string>}>> Scope or data error by UID.
	 * @throws UnexpectedValueException When a returned row cannot be attributed to any requested UID.
	 */
	public function read(array $uids, ?string $module): array {
		if ($uids === []) {
			return [];
		}
		if (count($uids) > 500) {
			throw new InvalidArgumentException('Too many users in a scope read');
		}
		$byKey = [];
		$scopes = [];
		foreach ($uids as $uid) {
			$key = IdentityKey::user($uid);
			if (isset($byKey[$key]) && $byKey[$key] !== $uid) {
				$scopes[$byKey[$key]] = new UnexpectedValueException('User identity collision');
				$scopes[$uid] = new UnexpectedValueException('User identity collision');
				continue;
			}
			$byKey[$key] = $uid;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.user_key', 'm.module', 'm.user_id', 'm.policy_rev')
			->selectAlias('i.module', 'item_module')
			->selectAlias('i.resource_key', 'resource_key')
			->selectAlias('i.resource_id', 'resource_id')
			->from(ResourceScopeMapper::MODES_TABLE, 'm')
			->leftJoin('m', ResourceScopeMapper::ITEMS_TABLE, 'i', $qb->expr()->eq('i.user_key', 'm.user_key'))
			->where($qb->expr()->in('m.user_key', array_map($qb->createNamedParameter(...), array_keys($byKey))));
		if ($module !== null) {
			$qb->andWhere($qb->expr()->eq('m.module', $qb->createNamedParameter($module)));
		}
		$result = $qb->executeQuery();
		$items = [];
		try {
			while (($row = $result->fetch()) !== false) {
				$uid = $byKey[(string)($row['user_key'] ?? '')] ?? null;
				if ($uid === null) {
					throw new UnexpectedValueException('Unknown user key in resource scope');
				}
				if (($scopes[$uid] ?? null) instanceof UnexpectedValueException) {
					continue;
				}
				$scopes[$uid] ??= [];
				$items[$uid] ??= [];
				try {
					self::collect($uid, $module, $row, $scopes[$uid], $items[$uid]);
				} catch (UnexpectedValueException $e) {
					$scopes[$uid] = $e;
					unset($items[$uid]);
				}
			}
		} finally {
			$result->closeCursor();
		}
		foreach ($scopes as $uid => $modules) {
			if ($modules instanceof UnexpectedValueException) {
				continue;
			}
			foreach (array_keys($modules) as $stored) {
				$ids = array_map('strval', array_keys($items[$uid][$stored] ?? []));
				if (count($ids) > ResourceScopeMapper::MAX_ITEMS) {
					$scopes[$uid] = new UnexpectedValueException('Invalid stored resource scope');
					break;
				}
				usort($ids, ScopeFamilies::for($stored)->compare(...));
				$scopes[$uid][$stored]['items'] = $ids;
			}
		}
		return $scopes;
	}

	/**
	 * @param array<string,mixed> $row One joined mode and optional item.
	 * @param array<string,array{policyRev:string, items:list<string>}> $scopes Modes collected for the UID.
	 * @param array<string,array<string,true>> $items Distinct resource IDs collected for the UID.
	 */
	private static function collect(string $uid, ?string $module, array $row, array &$scopes, array &$items): void {
		if (($row['user_id'] ?? null) !== $uid) {
			throw new UnexpectedValueException('User identity collision');
		}
		$stored = $row['module'] ?? null;
		if (!is_string($stored) || !in_array($stored, ResourceScopeMapper::MODULES, true) || ($module !== null && $stored !== $module)) {
			throw new UnexpectedValueException('Invalid stored resource scope');
		}
		try {
			$policyRev = DecimalCounter::validate((string)($row['policy_rev'] ?? ''), DecimalCounter::MAX);
		} catch (InvalidArgumentException $e) {
			throw new UnexpectedValueException('Invalid stored resource scope', 0, $e);
		}
		// One mode row per (user, module): every joined row of a module repeats the same revision.
		if (isset($scopes[$stored]) && $scopes[$stored]['policyRev'] !== $policyRev) {
			throw new UnexpectedValueException('Invalid stored resource scope');
		}
		$scopes[$stored] ??= ['policyRev' => $policyRev, 'items' => []];
		$itemModule = $row['item_module'] ?? null;
		$key = $row['resource_key'] ?? null;
		$id = $row['resource_id'] ?? null;
		if ($itemModule === null && $key === null && $id === null) {
			return; // the user has no item row at all
		}
		if (!is_string($itemModule) || !in_array($itemModule, ResourceScopeMapper::MODULES, true)
			|| !is_string($id) || !ScopeFamilies::for($itemModule)->accepts($id) || $key !== IdentityKey::resource($itemModule, $id)) {
			throw new UnexpectedValueException('Invalid stored resource scope');
		}
		// The join repeats each item once per mode row of the user; the primary key keeps them distinct.
		$items[$itemModule][$id] = true;
	}
}
