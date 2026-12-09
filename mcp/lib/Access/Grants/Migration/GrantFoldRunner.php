<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\GroupSourceClassifier;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Policy\SnapshotInvalidated;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\GroupGrantRows;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Db\GroupLifeMapper;
use OCP\Config\IUserConfig;
use OCP\IConfig;

/**
 * Applies the folds of stored grants (GrantFolds) once per installation, in one policy command: under the policy
 * mutex, with the revision moved, so every open admin page and every cached operation sees the new policy.
 *
 * Outside the mutex it reads what the directory knows: which groups holding an old operation may grant (trusted,
 * active) and their members. Under the mutex it reads the stored values and rows again (a change since then replays
 * the command), folds every group that held a source, then every user who stored a source or belongs to a granting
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
	 * @param GroupSourceClassifier $sources native group backends: whether a group may grant, and its members
	 * @param ReviewNoticeStore $notices admin review notices
	 */
	public function __construct(
		private PolicyWriter $writer,
		private IConfig $config,
		private IUserConfig $userConfig,
		private GroupGrantsMapper $groups,
		private GroupGrantRows $rows,
		private GroupLifeMapper $life,
		private GroupSourceClassifier $sources,
		private ReviewNoticeStore $notices,
	) {}

	/**
	 * @param list<GrantFold> $folds the folds of this version, in order
	 * @return list<string> ids of the folds applied by this call; [] when every one was already applied
	 * @throws PolicyUnavailable when the policy or the directory cannot be read or written; nothing is applied then
	 */
	public function run(array $folds): array {
		$pending = $this->pending($folds);
		if ($pending === []) {
			return [];
		}
		$found = $this->found($pending);
		$granting = $this->granting($found['groups']);
		$uids = array_keys($found['users']);
		foreach ($granting as $members) {
			array_push($uids, ...$members);
		}
		$uids = array_values(array_unique(array_map('strval', $uids)));
		sort($uids, SORT_STRING);
		$applied = [];
		$this->writer->runInternal($uids, static fn () => null,
			function () use ($folds, $found, $granting, $uids, &$applied): bool {
				$pending = $this->pending($folds);
				if ($this->found($pending) !== $found || $this->lifecycles(array_keys($granting)) !== array_fill_keys(array_keys($granting), GroupLifeMapper::ACTIVE)) {
					throw new SnapshotInvalidated();
				}
				$changes = [];
				foreach ($pending as $fold) {
					$after = [];
					array_push($changes, ...$fold->defaults(), ...$this->groups($fold, $after));
					// Read again per fold: an earlier fold of this run may have rewritten keys of the same module.
					array_push($changes, ...$this->users($fold, $uids, $this->found([$fold])['users'], $granting, $after));
					$applied[] = $fold->id;
				}
				$this->record($applied);
				$this->notices->appendHeld(self::NOTICE, $changes);
				return true;
			});
		return $applied;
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
		$applied = [];
		$this->writer->runInternal([], static fn () => null, function () use ($folds, &$applied): bool {
			$applied = array_map(static fn (GrantFold $fold): string => $fold->id, $this->pending($folds));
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
		$this->config->setAppValue(GrantPolicy::APP, self::APPLIED_KEY, json_encode([...$this->applied(), ...$ids], JSON_THROW_ON_ERROR));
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
		$ids = json_decode($this->config->getAppValue(GrantPolicy::APP, self::APPLIED_KEY, '[]'), true);
		if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_string') !== $ids) {
			throw new PolicyUnavailable('Applied grant folds are unreadable');
		}
		return $ids;
	}

	/**
	 * The stored individual values of every source of the folds, and the groups holding any of them.
	 *
	 * @param list<GrantFold> $folds folds to read
	 * @return array{users: array<string, array<string, string>>, groups: list<string>} raw values by uid and key; group ids
	 * @throws PolicyUnavailable when a group row is malformed or the storage fails
	 */
	private function found(array $folds): array {
		$users = $groups = [];
		try {
			foreach ($folds as $fold) {
				foreach ($fold->sources() as $operation) {
					$key = 'grant_' . $fold->module . '_' . $operation;
					foreach ($this->userConfig->getValuesByUsers(GrantPolicy::APP, $key) as $uid => $value) {
						$users[(string)$uid][$key] = (string)$value;
					}
					array_push($groups, ...$this->groups->groupsGranting($fold->module, $operation));
				}
			}
		} catch (\UnexpectedValueException|\OCP\DB\Exception $e) {
			throw new PolicyUnavailable('Cannot read the stored grants', previous: $e);
		}
		ksort($users, SORT_STRING);
		foreach ($users as &$values) {
			ksort($values, SORT_STRING);
		}
		unset($values);
		$groups = array_values(array_unique($groups));
		sort($groups, SORT_STRING);
		return ['users' => $users, 'groups' => $groups];
	}

	/**
	 * The groups that grant now (served by the native database backend and active), with their members: read through
	 * the directory, outside any transaction.
	 *
	 * @param list<string> $gids groups holding a source
	 * @return array<string, list<string>> members by granting group
	 * @throws PolicyUnavailable when a backend or a lifecycle cannot be read
	 */
	private function granting(array $gids): array {
		$out = [];
		foreach ($this->lifecycles($gids) as $gid => $state) {
			if ($state === GroupLifeMapper::ACTIVE && $this->sources->trusted((string)$gid)) {
				$members = array_values(array_map('strval', $this->sources->members((string)$gid)));
				sort($members, SORT_STRING);
				$out[(string)$gid] = $members;
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $gids groups
	 * @return array<string, string|null> lifecycle state by group, null without one
	 * @throws PolicyUnavailable when a lifecycle cannot be read
	 */
	private function lifecycles(array $gids): array {
		$out = [];
		try {
			foreach ($gids as $gid) {
				$out[(string)$gid] = $this->life->get((string)$gid)['state'] ?? null;
			}
		} catch (\UnexpectedValueException|\OCP\DB\Exception $e) {
			throw new PolicyUnavailable('Cannot read group lifecycles', previous: $e);
		}
		return $out;
	}

	/**
	 * Folds the rows of every group that held a source.
	 *
	 * @param GrantFold $fold the fold
	 * @param array<string, array{before: list<string>, after: list<string>}> $after receives what each group granted
	 *     in the module before and after
	 * @return list<array> review entries of the groups
	 * @throws PolicyUnavailable when a group row is malformed: nothing of the fold is written
	 */
	private function groups(GrantFold $fold, array &$after): array {
		$changes = [];
		foreach ($this->found([$fold])['groups'] as $gid) {
			try {
				$policy = $this->rows->read([$gid])[0];
			} catch (\UnexpectedValueException $e) {
				throw new PolicyUnavailable('Cannot read group grants', previous: $e);
			}
			$held = $policy['grants'][$fold->module] ?? [];
			foreach ($policy['unknownGrants'] ?? [] as $row) {
				if ($row['module'] === $fold->module) {
					$held[] = $row['operation'];
				}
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
			$after[$gid] = ['before' => $held, 'after' => $outcome['grants']];
			array_push($changes, ...$outcome['changes']);
		}
		return $changes;
	}

	/**
	 * Folds every user who stored a source or belongs to a granting group.
	 *
	 * @param GrantFold $fold the fold
	 * @param list<string> $uids the users of the command
	 * @param array<string, array<string, string>> $values raw values by uid and key, read under the mutex
	 * @param array<string, list<string>> $granting members by granting group
	 * @param array<string, array{before: list<string>, after: list<string>}> $groups what each group granted before and after
	 * @return list<array> review entries of the users
	 */
	private function users(GrantFold $fold, array $uids, array $values, array $granting, array $groups): array {
		$changes = [];
		$prefix = 'grant_' . $fold->module . '_';
		foreach ($uids as $uid) {
			$stored = $values[$uid] ?? [];
			$raw = $before = $after = [];
			foreach ($fold->sources() as $operation) {
				$raw[$operation] = $stored[$prefix . $operation] ?? null;
			}
			foreach ($granting as $gid => $members) {
				if (isset($groups[$gid]) && in_array($uid, $members, true)) {
					$before[] = $groups[$gid]['before'];
					$after[] = $groups[$gid]['after'];
				}
			}
			$outcome = $fold->user($uid, $raw, $before, $after);
			foreach ($outcome['values'] as $operation => $value) {
				$current = $stored[$prefix . $operation] ?? null;
				if ($value === null && $current !== null) {
					$this->config->deleteUserValue($uid, GrantPolicy::APP, $prefix . $operation);
				} elseif ($value !== null && $value !== $current) {
					$this->config->setUserValue($uid, GrantPolicy::APP, $prefix . $operation, $value);
				}
			}
			foreach ($fold->stale() as $operation) {
				if (isset($stored[$prefix . $operation])) {
					$this->config->deleteUserValue($uid, GrantPolicy::APP, $prefix . $operation);
				}
			}
			array_push($changes, ...$outcome['changes']);
		}
		return $changes;
	}
}
