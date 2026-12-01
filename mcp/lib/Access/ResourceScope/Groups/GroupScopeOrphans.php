<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\ResourceScope\Groups;

use InvalidArgumentException;
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey};
use OCP\IDBConnection;
use UnexpectedValueException;

/** Bounded saved-rule scan, filtered by fresh native existence without enumerating members or resources. */
final class GroupScopeOrphans {
	/**
	 * @param IDBConnection $db Official policy connection.
	 * @param GroupResourceScopeMapper $scopes Validated group rules.
	 * @param GroupScopeSource $source Fresh native existence, independent of grant trust.
	 */
	public function __construct(private IDBConnection $db, private GroupResourceScopeMapper $scopes, private GroupScopeSource $source) {}

	/**
	 * Pages scan at most 50 saved modes; an empty filtered page may still have more modes to scan.
	 * @param int $page One-based bounded page of saved rules.
	 * @return array{items:list<array{groupId:string,module:string,count:int}>,page:int,hasMore:bool} Opaque summaries only.
	 */
	public function page(int $page): array {
		if ($page < 1 || $page > 10000) {
			throw new InvalidArgumentException('Invalid page');
		}
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('group_key', 'group_id', 'module')->from(GroupResourceScopeMapper::MODES_TABLE)
			->orderBy('group_key')->addOrderBy('module')->setFirstResult(($page - 1) * 50)->setMaxResults(51)->executeQuery();
		try {
			$rows = $result->fetchAll();
		} finally {
			$result->closeCursor();
		}
		$more = count($rows) > 50;
		$items = [];
		foreach (array_slice($rows, 0, 50) as $row) {
			$gid = $row['group_id'];
			if (!is_string($gid) || IdentityKey::group($gid) !== $row['group_key']) {
				throw new UnexpectedValueException('Invalid saved group identity');
			}
			$scope = $this->scopes->forModule($gid, $row['module']) ?? throw new UnexpectedValueException('Missing saved group rule');
			if (!$this->source->exists($gid)) {
				$items[] = ['groupId' => $gid, 'module' => $scope->module, 'count' => count($scope->items)];
			}
		}
		return ['items' => $items, 'page' => $page, 'hasMore' => $more];
	}

	/**
	 * @param string $gid Exact GID from an orphan summary, revalidated independently of that summary.
	 * @return void
	 * @throws InvalidArgumentException When the group exists now; live groups use the member-based editor.
	 */
	public function requireMissing(string $gid): void {
		if ($this->source->exists($gid)) {
			throw new InvalidArgumentException('Group exists');
		}
	}
}
