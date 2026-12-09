<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey};
use Throwable;

/** Reads group restrictions for one fresh membership, never granting or materializing a member's policy. */
final class GroupScopeReader {
	/**
	 * @param GroupResourceScopeMapper $scopes Group-only storage.
	 * @param GroupScopeSource $source Fresh native source admission.
	 */
	public function __construct(private GroupResourceScopeMapper $scopes, private GroupScopeSource $source) {}

	/**
	 * Called inside the resolver's revision window, after MembershipReader's fresh native read.
	 * @param list<string> $gids Exact GIDs, independent of the groups eligible to grant.
	 * @return list<GroupScope> Immutable restrictions; an absent family contributes no predicate.
	 * @throws PolicyUnavailable For directory, identity or storage failure, never an empty permissive membership.
	 */
	public function read(array $gids): array {
		try {
			$seen = $result = [];
			foreach ($gids as $gid) {
				$key = IdentityKey::group($gid);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$stored = $this->scopes->forGroup($gid);
				if ($stored === []) {
					continue;
				}
				$this->source->assertWritable($gid);
				array_push($result, ...array_values($stored));
			}
			return $result;
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Cannot read group resource scopes', previous: $e);
		}
	}
	/**
	 * @param string $module Registered scope family.
	 * @return list<string> Groups with a stored restriction of this family.
	 */
	public function groupsWithScope(string $module): array {
		return $this->scopes->groupsWithScope($module);
	}

}
