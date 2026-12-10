<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\ModuleDenial;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeReader;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Db\GroupLifeMapper;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCP\IConfig;

/** Batch read for the activation notice, which already restricts candidates to the app's audience. */
final class OptionalAppDefaultReads {
	public function __construct(
		private IConfig $config,
		private GrantFoldGate $foldGate,
		private GroupGrantsMapper $grants,
		private GroupLifeMapper $life,
		private GroupSourceClassifier $classifier,
		private ResourceScopeMapper $scopes,
		private GroupScopeReader $groupScopes,
	) {}

	/**
	 * Read only the grant sources and scope for one optional app's default read.
	 * The notice recorder compares the policy revision before using these read-only results.
	 * @param string $module Optional app module that allows read by default.
	 * @param list<string> $uids Connected, eligible candidates from the newly enabled app audience.
	 * @return list<string> Default readers whose scope still admits resources.
	 */
	public function uids(string $module, array $uids): array {
		if ($uids === [] || !GrantPolicy::inCatalog($module, 'read') || !GrantPolicy::defaultGranted($module, 'read')
			|| in_array($module, $this->foldGate->blocked(), true)) {
			return [];
		}
		$grantedByGroup = [];
		foreach ($this->life->forGroups($this->grants->groupsGranting($module, 'read')) as $life) {
			if ($life['state'] === GroupLifeMapper::ACTIVE) {
				$members = $this->classifier->trustedMembersReader($life['groupId']);
				$grantedByGroup += $members === null ? [] : array_fill_keys($members(), true);
			}
		}
		$candidates = array_diff_key(array_fill_keys($uids, true), $grantedByGroup);
		$scoped = in_array($module, ResourceScopeMapper::MODULES, true);
		$groupItems = [];
		if ($scoped && $candidates !== []) {
			foreach ($this->groupScopes->groupsWithScope($module) as $gid) {
				$members = array_intersect_key($candidates, array_fill_keys($this->classifier->members($gid), true));
				if ($members === []) {
					continue;
				}
				try {
					$scopes = $this->groupScopes->read([$gid]);
				} catch (PolicyUnavailable) {
					// An unreadable group scope makes its members' scoped read unavailable.
					$candidates = array_diff_key($candidates, $members);
					continue;
				}
				foreach ($scopes as $scope) {
					if ($scope->module === $module) {
						foreach ($members as $uid => $_) {
							$groupItems[$uid][] = $scope->items;
						}
					}
				}
			}
		}

		$result = [];
		foreach (array_chunk(array_map('strval', array_keys($candidates)), 500) as $batch) {
			$overrides = $this->config->getUserValueForUsers(GrantPolicy::APP, 'grant_' . $module . '_read', $batch);
			$denials = $this->config->getUserValueForUsers(GrantPolicy::APP, ModuleDenial::key($module), $batch);
			// Any stored value displaces the default, including a malformed override or module denial.
			$batch = array_values(array_diff($batch, array_keys($overrides + $denials)));
			$personalItems = $scoped ? $this->scopes->itemsForUsers($batch, $module) : [];
			foreach ($batch as $uid) {
				$selections = $groupItems[$uid] ?? [];
				if (isset($personalItems[$uid])) {
					$selections[] = $personalItems[$uid];
				}
				// The optional default-read families use exact IDs. Files and Mail do not enter this notice.
				if ($selections === [] || array_reduce(array_slice($selections, 1), array_intersect(...), $selections[0]) !== []) {
					$result[] = $uid;
				}
			}
		}
		return $result;
	}
}
