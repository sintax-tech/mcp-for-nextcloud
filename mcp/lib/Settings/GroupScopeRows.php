<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScope, GroupScopeActivation};
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\IdentityKey;

/** Present saved group restrictions without granting access, enumerating content or resolving member policy. */
final class GroupScopeRows {
	/** @param GroupScopeActivation $activation Existing code barrier, never opened by presentation. */
	public function __construct(private GroupScopeActivation $activation) {}

	/**
	 * This is an internal presentation model, not an HTTP read or an effective-scope calculation. The caller must
	 * obtain a complete, revision-consistent group read before using it; a failed read must never be replaced by [].
	 * @param string $groupId Exact GID of the administrator's current group, independent of any UID.
	 * @param array<string,GroupScope> $scopes Complete saved restrictions indexed by family; absence is neutral.
	 * @return list<array{subjectType:string,groupId:string,module:string,mode:string,count:?int,active:bool}> Rows in family order.
	 * @throws InvalidArgumentException When a stored row belongs to another group/family or is malformed.
	 */
	public function forGroup(string $groupId, array $scopes): array {
		IdentityKey::group($groupId);
		$modules = ScopeFamilies::modules();
		foreach ($scopes as $module => $scope) {
			if (!in_array($module, $modules, true) || !$scope instanceof GroupScope
				|| $scope->groupId !== $groupId || $scope->module !== $module) {
				throw new InvalidArgumentException('Invalid saved group scope');
			}
		}
		$rows = [];
		foreach ($modules as $module) {
			$scope = $scopes[$module] ?? null;
			$rows[] = [
				'subjectType' => 'group', 'groupId' => $groupId, 'module' => $module,
				'mode' => $scope === null ? 'unrestricted' : 'restricted',
				'count' => $scope === null ? null : count($scope->items),
				'active' => $this->activation->isActive($module),
			];
		}
		return $rows;
	}
}
