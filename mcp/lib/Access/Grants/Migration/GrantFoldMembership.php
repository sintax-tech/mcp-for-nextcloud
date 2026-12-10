<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use Closure;
use OCA\Mcp\Access\Policy\GroupSourceClassifier;
use OCA\Mcp\Access\Policy\SnapshotInvalidated;
use OCA\Mcp\Db\GroupLifeMapper;

/** Supplies group membership to the migration and detects a stale basis for an individual Allow. */
final class GrantFoldMembership {
	/** @param GroupSourceClassifier $sources Native group backends. */
	public function __construct(private GroupSourceClassifier $sources) {}

	/**
	 * @param list<array{groupId:string,state:string}> $lifecycles Candidate groups and their lifecycle states.
	 * @return array<int|string,array{read:Closure():array<string,string>,users:array<string,string>}> Trusted readers and initial members by group.
	 */
	public function prepare(array $lifecycles): array {
		$groups = [];
		foreach ($lifecycles as $lifecycle) {
			if ($lifecycle['state'] !== GroupLifeMapper::ACTIVE) {
				continue;
			}
			$gid = $lifecycle['groupId'];
			$read = $this->sources->trustedMembersReader($gid);
			if ($read !== null) {
				$groups[$gid] = ['read' => $read, 'users' => $read()];
			}
		}
		return $groups;
	}

	/**
	 * Rechecks the local membership behind a proposed individual Allow. Each relevant group is read once per attempt.
	 * @param string $uid Exact native user identity.
	 * @param list<int|string> $gids Groups that contributed to the user's snapshot.
	 * @param array<int|string,array{read:Closure():array<string,string>,users:array<string,string>}> $groups Prepared readers.
	 * @param array<int|string,array<string,string>> $fresh Cached confirmation reads in the current attempt.
	 * @throws SnapshotInvalidated If the command needs to prepare again against current membership.
	 */
	public function confirm(string $uid, array $gids, array $groups, array &$fresh): void {
		$key = hash('sha256', $uid);
		foreach ($gids as $gid) {
			$fresh[$gid] ??= $groups[$gid]['read']();
			if (($fresh[$gid][$key] ?? null) !== $uid) {
				throw new SnapshotInvalidated();
			}
		}
	}
}
