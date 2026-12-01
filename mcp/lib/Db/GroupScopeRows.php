<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Db;

use OCA\Mcp\Access\ResourceScope\Groups\GroupScope;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCP\IDBConnection;
use UnexpectedValueException;

/** Reads and verifies group scope identities in one statement, without a permissive partial result. */
final class GroupScopeRows {
	/** @param IDBConnection $db The official singleton connection shared with the policy writer. */
	public function __construct(private IDBConnection $db) {}

	/**
	 * The join includes every item of the group, even in another family. Items without a mode are neutral, as for
	 * user scopes; when joined to a mode they are still validated. No mode means no restriction and no read-side write.
	 * @param string $gid Exact native GID.
	 * @return array<string,GroupScope> Restricted families, ordered by module bytes.
	 * @throws UnexpectedValueException For inconsistent identities, revisions or rows; no partial set is returned.
	 * @throws \OCP\DB\Exception On storage failure.
	 */
	public function read(string $gid): array {
		$key = IdentityKey::group($gid);
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('m.module', 'm.group_id', 'm.policy_rev')
			->selectAlias('i.module', 'item_module')->selectAlias('i.resource_key', 'resource_key')->selectAlias('i.resource_id', 'resource_id')
			->from(GroupResourceScopeMapper::MODES_TABLE, 'm')
			->leftJoin('m', GroupResourceScopeMapper::ITEMS_TABLE, 'i', $qb->expr()->eq('i.group_key', 'm.group_key'))
			->where($qb->expr()->eq('m.group_key', $qb->createNamedParameter($key)))->executeQuery();
		$modes = $items = [];
		try {
			while (($row = $result->fetch()) !== false) {
				if (($row['group_id'] ?? null) !== $gid) {
					throw new UnexpectedValueException('Group scope identity collision');
				}
				$module = $row['module'] ?? null;
				try {
					if (!is_string($module)) { throw new \InvalidArgumentException(); }
					ScopeFamilies::for($module);
					$revision = DecimalCounter::validate((string)($row['policy_rev'] ?? ''), DecimalCounter::MAX);
				} catch (\InvalidArgumentException $e) {
					throw new UnexpectedValueException('Invalid stored group scope', previous: $e);
				}
				if (isset($modes[$module]) && $modes[$module] !== $revision) {
					throw new UnexpectedValueException('Inconsistent group scope revision');
				}
				$modes[$module] = $revision;
				if ($row['item_module'] === null && $row['resource_key'] === null && $row['resource_id'] === null) { continue; }
				[$family, $id] = self::item($row['item_module'], $row['resource_key'], $row['resource_id']);
				$items[$family][IdentityKey::resource($family, $id)] = $id;
			}
		} finally { $result->closeCursor(); }
		$scopes = [];
		foreach ($modes as $module => $revision) {
			try {
				$scopes[$module] = new GroupScope($gid, $module, $revision, GroupScope::normalize($module, array_values($items[$module] ?? [])));
			} catch (\InvalidArgumentException $e) {
				throw new UnexpectedValueException('Invalid stored group scope', previous: $e);
			}
		}
		ksort($scopes, SORT_STRING);
		return $scopes;
	}

	/**
	 * Verifies even orphan rows before replacing a family's data.
	 * @param string $gid Exact GID.
	 * @param string $module Registered family.
	 * @return void
	 * @throws UnexpectedValueException For corrupt rows, before any delete.
	 * @throws \OCP\DB\Exception On storage failure.
	 */
	public function verifyItems(string $gid, string $module): void {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('module', 'resource_key', 'resource_id')->from(GroupResourceScopeMapper::ITEMS_TABLE)
			->where($qb->expr()->eq('group_key', $qb->createNamedParameter(IdentityKey::group($gid))))
			->andWhere($qb->expr()->eq('module', $qb->createNamedParameter($module)))->executeQuery();
		$count = 0;
		try {
			while (($row = $result->fetch()) !== false) {
				self::item($row['module'], $row['resource_key'], $row['resource_id']);
				if (++$count > GroupScope::MAX_ITEMS) { throw new UnexpectedValueException('Invalid stored group scope'); }
			}
		} finally { $result->closeCursor(); }
	}

	/** @param mixed $module Stored family. @param mixed $key Stored digest. @param mixed $id Stored original ID.
	 * @return array{string,string} Verified family and original ID.
	 * @throws UnexpectedValueException For a corrupt row.
	 */
	private static function item(mixed $module, mixed $key, mixed $id): array {
		try {
			if (!is_string($module) || !is_string($id) || !ScopeFamilies::for($module)->accepts($id)
				|| $key !== IdentityKey::resource($module, $id)) {
				throw new \InvalidArgumentException();
			}
		} catch (\InvalidArgumentException $e) { throw new UnexpectedValueException('Invalid stored group scope item', previous: $e); }
		return [$module, $id];
	}
}
