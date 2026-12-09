<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\GroupGrantRows;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Db\GroupLifeMapper;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\IConfig;

/**
 * Applies the folds of stored grants (GrantFolds) once per installation, in one policy command: under the policy
 * mutex, with the revision moved, so every open admin page and every cached operation sees the new policy.
 *
 * Outside the mutex it reads what the directory knows: which groups holding an old operation may grant (trusted,
 * active) and their members. Under the mutex it reads the stored values and rows (a policy revision change during
 * directory preparation replays the command), folds every group that held a source, then every user who stored a source or belongs to a granting
 * group (GrantFold), removes the stale keys and rows, records the fold id as applied and appends the review entries to
 * the 'grant_fold' notice of the admin page. A fold already applied is skipped, so running again changes nothing.
 * A fresh install only records the ids (markInstalled), since it never had the old operations.
 */
final class GrantFoldRunner {
	/** App config key of the ids of the folds already applied (JSON list). */
	public const APPLIED_KEY = 'grant_folds_applied';
	/** Notice the review entries go to. */
	public const NOTICE = 'grant_fold';

	/**
	 * @param PolicyWriter $writer policy transaction, mutex and revision
	 * @param IConfig $config official raw policy values, as the matrix writes them
	 * @param IUserConfig $userConfig official enumeration of the users who stored a key
	 * @param GroupGrantsMapper $groups groups holding a stored grant
	 * @param GroupGrantRows $rows exact group rows, known or not
	 * @param GroupLifeMapper $life group lifecycles: only an active group grants
	 * @param GrantFoldMembership $membership directory preparation and local membership confirmation
	 * @param ReviewNoticeStore $notices admin review notices
	 */
	public function __construct(
		private PolicyWriter $writer,
		private IConfig $config,
		private IUserConfig $userConfig,
		private GroupGrantsMapper $groups,
		private GroupGrantRows $rows,
		private GroupLifeMapper $life,
		private GrantFoldMembership $membership,
		private ReviewNoticeStore $notices,
	) {}

	/**
	 * @param list<GrantFold> $folds the folds of this version, in order
	 * @return list<string> ids of the folds applied by this call; [] when every one was already applied
	 * @throws PolicyUnavailable when the policy or the directory cannot be read or written; nothing is applied then
	 */
	public function run(array $folds): array {
		if ($folds === []) {
			return [];
		}
		$applied = [];
		$this->writer->runInternal([], fn (): array => $this->prepare($this->pending($folds)),
			function (array $prepared) use ($folds, &$applied): bool {
				$applied = [];
				$pending = $this->pending($folds);
				if ($pending === []) {
					return false;
				}
				$notices = [];
				foreach ($pending as $fold) {
					if (in_array($fold->id, $applied, true)) {
						continue;
					}
					$notice = $fold->preset?->notice ?? self::NOTICE;
					$notices[$notice] ??= ['items' => [], 'total' => 0];
					$this->collect($notices[$notice], $fold->defaults());
					$groups = $this->groups($fold, $prepared[$fold->module]['gids'], $notices[$notice]);
					$this->users($fold, $prepared[$fold->module]['members'], $groups, $notices[$notice]);
					$applied[] = $fold->id;
				}
				$this->record($applied);
				foreach ($notices as $notice => $changes) {
					$this->notices->appendHeld($notice, $changes['items'], $changes['total']);
				}
				return true;
			});
		return $applied;
	}

	/**
	 * @param list<GrantFold> $folds currently registered folds
	 * @return list<string> Ids applied, including an interrupted install finished by this call.
	 * @throws PolicyUnavailable When the migration cannot be completed.
	 */
	public function resume(array $folds): array {
		if ($folds === []) {
			return [];
		}
		$fresh = GrantFoldGate::installedFresh($this->config) ?? throw new PolicyUnavailable('Fresh grant folds are unreadable');
		$install = array_values(array_filter($folds, static fn (GrantFold $fold): bool => in_array($fold->id, $fresh, true)));
		return [...$this->markInstalled($install), ...$this->run($folds)];
	}

	/**
	 * Records every fold as applied without folding: a fresh install never stored the old operations, so it has
	 * nothing to fold and nothing to review.
	 *
	 * @param list<GrantFold> $folds the folds of this version
	 * @return list<string> ids recorded now
	 * @throws PolicyUnavailable when the policy cannot be written
	 */
	public function markInstalled(array $folds): array {
		if ($folds === []) { return []; }
		$applied = [];
		$this->writer->runInternal([], static fn () => null, function () use ($folds, &$applied): bool {
			$applied = array_values(array_unique(array_map(static fn (GrantFold $fold): string => $fold->id, $this->pending($folds))));
			if ($applied === []) {
				return false;
			}
			$this->record($applied);
			return true;
		});
		return $applied;
	}

	/** @param list<string> $ids folds applied now @return void */
	private function record(array $ids): void {
		$this->config->setAppValue(GrantPolicy::APP, self::APPLIED_KEY, json_encode(array_values(array_unique([...$this->applied(), ...$ids])), JSON_THROW_ON_ERROR));
	}

	/**
	 * @param list<GrantFold> $folds candidate folds
	 * @return list<GrantFold> those not applied yet
	 */
	private function pending(array $folds): array {
		$applied = $this->applied();
		return array_values(array_filter($folds, static fn (GrantFold $fold): bool => !in_array($fold->id, $applied, true)));
	}

	/** @return list<string> ids already applied; an unreadable value fails closed */
	private function applied(): array {
		return GrantFoldGate::applied($this->config) ?? throw new PolicyUnavailable('Applied grant folds are unreadable');
	}

	/**
	 * Determines the groups to visit and reads their membership outside the mutex. The policy writer checks that
	 * the revision still matches this preparation before applying. Under the mutex, active lifecycles are checked
	 * again because deletion can suspend a group without moving the policy revision.
	 * @param list<GrantFold> $pending candidate folds
	 * @return array<string, array{gids:list<string>, members:array<int|string,array{read:\Closure():array<string,string>,users:array<string,string>}>}> directory input by module
	 * @throws PolicyUnavailable If storage or the directory cannot be read.
	 */
	private function prepare(array $pending): array {
		$operations = $prepared = [];
		foreach ($pending as $fold) {
			$operations[$fold->module] = array_unique([...($operations[$fold->module] ?? []), ...$fold->sources()]);
		}
		try {
			foreach ($operations as $module => $sources) {
				$gids = [];
				foreach ($sources as $operation) {
					array_push($gids, ...$this->groups->groupsGranting($module, $operation));
				}
				$gids = array_values(array_unique($gids));
				sort($gids, SORT_STRING);
				$prepared[$module] = ['gids' => $gids, 'members' => $this->membership->prepare($this->life->forGroups($gids))];
			}
		} catch (\UnexpectedValueException|\OCP\DB\Exception $e) {
			throw new PolicyUnavailable('Cannot read the stored grants', previous: $e);
		}
		return $prepared;
	}

	/**
	 * Folds the stored rows of the groups that held a source, using a single batched read.
	 * @param GrantFold $fold the fold
	 * @param list<string> $gids group candidates from directory preparation
	 * @param array{items:list<array>, total:int} $changes review entries and total
	 * @return array<string, array{before:list<string>, after:list<string>}> group grants by group id
	 * @throws PolicyUnavailable When a group row or lifecycle is malformed.
	 */
	private function groups(GrantFold $fold, array $gids, array &$changes): array {
		try {
			$policies = $this->rows->read($gids);
			$lifecycles = array_column($this->life->forGroups($gids), 'state', 'groupId');
		} catch (\UnexpectedValueException|\OCP\DB\Exception $e) {
			throw new PolicyUnavailable('Cannot read group grants', previous: $e);
		}
		$groups = [];
		foreach ($policies as $policy) {
			$gid = $policy['groupId'];
			$held = $policy['grants'][$fold->module] ?? [];
			foreach ($policy['unknownGrants'] ?? [] as $row) {
				if ($row['module'] === $fold->module) {
					$held[] = $row['operation'];
				}
			}
			if (array_intersect($fold->sources(), $held) === []) {
				continue;
			}
			$outcome = $fold->group($gid, $held);
			foreach ($fold->rules as $rule) {
				$was = in_array($rule->result, $held, true);
				$now = in_array($rule->result, $outcome['grants'], true);
				if ($now && !$was) {
					$this->rows->add($gid, $fold->module, $rule->result);
				} elseif (!$now && $was) {
					$this->rows->remove($gid, $fold->module, $rule->result);
				}
			}
			foreach (array_intersect($fold->stale(), $held) as $operation) {
				$this->rows->remove($gid, $fold->module, $operation);
			}
			if (($lifecycles[$gid] ?? null) === GroupLifeMapper::ACTIVE) {
				$groups[$gid] = ['before' => $held, 'after' => $outcome['grants']];
			}
			$this->collect($changes, $outcome['changes']);
		}
		return $groups;
	}

	/**
	 * Reads every source once in bulk under the mutex, then folds users with a stored source or a granting group.
	 * @param GrantFold $fold the fold
	 * @param array<int|string,array{read:\Closure():array<string,string>,users:array<string,string>}> $members trusted group membership
	 * @param array<string, array{before:list<string>, after:list<string>}> $groups active grants before and after
	 * @param array{items:list<array>, total:int} $changes review entries and total
	 * @return void
	 */
	private function users(GrantFold $fold, array $members, array $groups, array &$changes): void {
		$users = $membership = $fresh = [];
		$prefix = 'grant_' . $fold->module . '_';
		foreach ($fold->sources() as $operation) {
			foreach ($this->userConfig->getValuesByUsers(GrantPolicy::APP, $prefix . $operation, ValueType::MIXED) as $uid => $value) {
				$users[':' . $uid][$operation] = $value;
			}
		}
		foreach (array_intersect_key($members, $groups) as $gid => $group) {
			foreach ($group['users'] as $uid) {
				$users[':' . $uid] ??= [];
				$membership[':' . $uid][$gid] = $groups[$gid];
			}
		}
		ksort($users, SORT_STRING);
		foreach ($users as $key => $stored) {
			$uid = substr($key, 1);
			$raw = array_map(static fn (mixed $value): string => $value === '1' ? '1' : '0', $stored);
			$memberGrants = $membership[$key] ?? [];
			$outcome = $fold->user($uid, $raw, array_column($memberGrants, 'before'), array_column($memberGrants, 'after'));
			if ($memberGrants !== [] && in_array('1', $outcome['values'], true)) {
				$individual = $fold->user($uid, $raw, [], [])['values'];
				$allows = array_filter($outcome['values'], static fn (?string $value): bool => $value === '1');
				if (array_diff_assoc($allows, $individual) !== []) {
					$this->membership->confirm($uid, array_keys($memberGrants), $members, $fresh);
				}
			}
			$writes = [];
			foreach ($outcome['values'] as $operation => $value) {
				if ($value !== ($stored[$operation] ?? null) || ($value === null && array_key_exists($operation, $stored))) {
					$writes[$operation] = $value;
				}
			}
			foreach ($fold->stale() as $operation) {
				if (array_key_exists($operation, $stored)) {
					$writes[$operation] = null;
				}
			}
			if ($writes !== []) {
				$this->writer->touchUserConfig($uid);
				foreach ($writes as $operation => $value) {
					if ($value === null) {
						$this->config->deleteUserValue($uid, GrantPolicy::APP, $prefix . $operation);
					} else {
						$this->config->setUserValue($uid, GrantPolicy::APP, $prefix . $operation, $value);
					}
				}
			}
			$this->collect($changes, $outcome['changes']);
		}
	}

	/**
	 * @param array{items:list<array>, total:int} $notice review entries and total
	 * @param list<array> $entries entries for one subject
	 * @return void
	 */
	private function collect(array &$notice, array $entries): void {
		$notice['total'] += count($entries);
		$room = ReviewNoticeStore::MAX_ITEMS - count($notice['items']);
		array_push($notice['items'], ...array_slice($entries, 0, $room));
	}
}
