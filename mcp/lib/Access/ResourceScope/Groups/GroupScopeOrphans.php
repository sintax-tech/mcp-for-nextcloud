<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use InvalidArgumentException;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use UnexpectedValueException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Bounded saved-rule scan, filtered by fresh native existence without enumerating members or resources. */
final class GroupScopeOrphans {
	/**
	 * @param GroupResourceScopeMapper $scopes Validated group rules.
	 * @param GroupScopeSource $source Fresh native existence, independent of grant trust.
	 */
	public function __construct(private GroupResourceScopeMapper $scopes, private GroupScopeSource $source) {}

	/**
	 * Pages scan at most 50 saved modes; an empty filtered page may still have more modes to scan.
	 * @param int $page One-based bounded page of saved rules.
	 * @throws InvalidArgumentException For invalid pagination.
	 * @throws UnexpectedValueException For corrupt stored modes.
	 * @throws PolicyUnavailable For unavailable or ambiguous native group existence.
	 * @throws \OCP\DB\Exception On storage failure.
	 * @return array{items:list<array{groupId:string,module:string,count:int}>,page:int,hasMore:bool} Opaque summaries only.
	 */
	public function page(int $page): array {
		if ($page < 1 || $page > 10000) {
			throw new InvalidArgumentException('Invalid page');
		}
		$rows = $this->scopes->modesPage(($page - 1) * 50, 51);
		$more = count($rows) > 50;
		$items = [];
		foreach (array_slice($rows, 0, 50) as $scope) {
			if (!$this->source->exists($scope->groupId)) {
				$items[] = ['groupId' => $scope->groupId, 'module' => $scope->module, 'count' => count($scope->items)];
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
