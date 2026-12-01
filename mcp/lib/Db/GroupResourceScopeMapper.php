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

/** Persistent group restrictions: no lifecycle purge, fake UID, grant or member materialization. */
final class GroupResourceScopeMapper {
	public const MODES_TABLE = 'mcp_group_scope_modes';
	public const ITEMS_TABLE = 'mcp_group_scope_items';

	/** @param IDBConnection $db The official singleton connection shared with the policy writer. */
	public function __construct(private IDBConnection $db) {}

	/**
	 * @param string $gid Exact native GID.
	 * @return array<string,GroupScope> Restricted families only; an empty item set denies the family.
	 * @throws \InvalidArgumentException For an invalid GID.
	 * @throws \UnexpectedValueException For inconsistent stored data.
	 * @throws \OCP\DB\Exception On storage failure.
	 */
	public function forGroup(string $gid): array {
		return (new GroupScopeRows($this->db))->read($gid);
	}

	/**
	 * @param string $gid Exact GID, never a UID.
	 * @param string $module Registered scope family.
	 * @return GroupScope|null Null means the group has no restriction for the family.
	 * @throws \InvalidArgumentException For an invalid GID or family.
	 * @throws \UnexpectedValueException For inconsistent stored data.
	 * @throws \OCP\DB\Exception On storage failure.
	 */
	public function forModule(string $gid, string $module): ?GroupScope {
		ScopeFamilies::for($module);
		return $this->forGroup($gid)[$module] ?? null;
	}

	/**
	 * Replaces one group's restriction within the existing policy transaction and mutex. Verifies all visible
	 * modes/items, including orphan items of the target family, before any deletion. Only an explicit null removes
	 * the mode. Group deletion/recreation never calls this method implicitly.
	 * @param string $gid Exact GID.
	 * @param string $module Registered scope family.
	 * @param list<string>|null $items Canonical unique sorted identities; null removes the restriction.
	 * @param string $revision Canonical revision of the saving policy commit.
	 * @return void
	 * @throws \LogicException Outside the policy writer's transaction.
	 * @throws \InvalidArgumentException For invalid command data.
	 * @throws \UnexpectedValueException For corrupt rows, before deleting anything.
	 * @throws \OCP\DB\Exception On statement failure; the enclosing writer rolls back the transaction.
	 */
	public function replace(string $gid, string $module, ?array $items, string $revision): void {
		if (!$this->db->inTransaction()) { throw new \LogicException('Group scopes change only inside the policy writer transaction'); }
		$key = IdentityKey::group($gid);
		ScopeFamilies::for($module);
		DecimalCounter::validate($revision, DecimalCounter::MAX);
		$scope = $items === null ? null : new GroupScope($gid, $module, $revision, $items);
		$reader = new GroupScopeRows($this->db);
		$reader->read($gid);
		$reader->verifyItems($gid, $module);
		foreach ([self::ITEMS_TABLE, self::MODES_TABLE] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('group_key', $qb->createNamedParameter($key)))
				->andWhere($qb->expr()->eq('module', $qb->createNamedParameter($module)))->executeStatement();
		}
		if ($scope === null) { return; }
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::MODES_TABLE)->setValue('group_key', $qb->createNamedParameter($key))
			->setValue('module', $qb->createNamedParameter($module))->setValue('group_id', $qb->createNamedParameter($gid))
			->setValue('policy_rev', $qb->createNamedParameter($revision))->executeStatement();
		foreach ($scope->items as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(self::ITEMS_TABLE)->setValue('group_key', $qb->createNamedParameter($key))
				->setValue('module', $qb->createNamedParameter($module))->setValue('resource_key', $qb->createNamedParameter(IdentityKey::resource($module, $id)))
				->setValue('resource_id', $qb->createNamedParameter($id))->executeStatement();
		}
	}
}
