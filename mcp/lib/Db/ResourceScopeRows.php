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
	 * The modes of the requested users, optionally of one module, with their items, in one statement: two reads outside a
	 * transaction could pair a mode of one commit with the items of another. The join is by user only, so every item
	 * row of the user is verified, even one of another module or without a mode, and a single
	 * invalid row fails the whole read; items without a mode still have no effect.
	 *
	 * @param list<string> $uids Up to 500 user IDs.
	 * @return array<string,array<string,array{policyRev:string, items:list<string>}>> By UID and module.
	 * @throws UnexpectedValueException for another identity under the same digest, or an invalid row
	 */
	public function read(array $uids, ?string $module): array {
		if ($uids === []) {
			return [];
		}
		if (count($uids) > 500) {
			throw new InvalidArgumentException('Too many users in a scope read');
		}
		$byKey = [];
		foreach ($uids as $uid) {
			$byKey[IdentityKey::user($uid)] = $uid;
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
		$scopes = [];
		$items = [];
		try {
			while (($row = $result->fetch()) !== false) {
				$uid = $byKey[(string)($row['user_key'] ?? '')] ?? null;
				if ($uid === null || ($row['user_id'] ?? null) !== $uid) {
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
				if (isset($scopes[$uid][$stored]) && $scopes[$uid][$stored]['policyRev'] !== $policyRev) {
					throw new UnexpectedValueException('Invalid stored resource scope');
				}
				$scopes[$uid][$stored] ??= ['policyRev' => $policyRev, 'items' => []];
				$itemModule = $row['item_module'] ?? null;
				$key = $row['resource_key'] ?? null;
				$id = $row['resource_id'] ?? null;
				if ($itemModule === null && $key === null && $id === null) {
					continue; // the user has no item row at all
				}
				if (!is_string($itemModule) || !in_array($itemModule, ResourceScopeMapper::MODULES, true)
					|| !is_string($id) || !ScopeFamilies::for($itemModule)->accepts($id) || $key !== IdentityKey::resource($itemModule, $id)) {
					throw new UnexpectedValueException('Invalid stored resource scope');
				}
				// The join repeats each item once per mode row of the user; the primary key keeps them distinct.
				$items[$uid][$itemModule][$id] = true;
			}
		} finally {
			$result->closeCursor();
		}
		foreach ($scopes as $uid => &$modules) {
			foreach ($modules as $stored => &$scope) {
				$ids = array_map('strval', array_keys($items[$uid][$stored] ?? []));
				usort($ids, ScopeFamilies::for($stored)->compare(...));
				if (count($ids) > ResourceScopeMapper::MAX_ITEMS) {
					throw new UnexpectedValueException('Invalid stored resource scope');
				}
				$scope['items'] = $ids;
			}
			unset($scope);
		}
		unset($modules);
		return $scopes;
	}
}
