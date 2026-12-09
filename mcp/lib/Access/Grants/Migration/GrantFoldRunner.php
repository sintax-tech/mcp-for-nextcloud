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
use OCA\Mcp\Access\Policy\SnapshotInvalidated;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\GroupGrantRows;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCP\Config\IUserConfig;
use OCP\IConfig;

/**
 * Applies the folds of stored grants (GrantFolds) once per installation, in one policy command: under the policy
 * mutex, with the revision moved, so every open admin page and every cached operation sees the new policy.
 *
 * For each pending fold it rewrites the individual values of every user who stored any of its sources, the rows of
 * every group that granted any of them, removes the stale keys and rows, records its id as applied and appends the
 * review entries (GrantFold) to the 'grant_fold' notice of the admin page. A fold already applied is skipped, so
 * running again changes nothing. It needs no terminal: the repair step of an install or an upgrade calls it.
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
	 * @param ReviewNoticeStore $notices admin review notices
	 */
	public function __construct(
		private PolicyWriter $writer,
		private IConfig $config,
		private IUserConfig $userConfig,
		private GroupGrantsMapper $groups,
		private GroupGrantRows $rows,
		private ReviewNoticeStore $notices,
	) {}

	/**
	 * @param list<GrantFold> $folds the folds of this version, in order
	 * @return list<string> ids of the folds applied by this call; [] when every one was already applied
	 * @throws PolicyUnavailable when the policy cannot be read or written; nothing is applied then
	 */
	public function run(array $folds): array {
		$pending = $this->pending($folds);
		if ($pending === []) {
			return [];
		}
		$found = $this->found($pending);
		$applied = [];
		$this->writer->runInternal(array_keys($found['users']), static fn () => null,
			function () use ($folds, $found, &$applied): bool {
				$pending = $this->pending($folds);
				$now = $this->found($pending);
				if ($now !== $found) {
					throw new SnapshotInvalidated();
				}
				$changes = [];
				foreach ($pending as $fold) {
					// Read again per fold: an earlier fold of this run may have rewritten keys of the same module.
					array_push($changes, ...$fold->defaults(), ...$this->groups($fold), ...$this->users($fold, $this->found([$fold])['users']));
					$applied[] = $fold->id;
				}
				$done = [...$this->applied(), ...$applied];
				$this->config->setAppValue(GrantPolicy::APP, self::APPLIED_KEY, json_encode($done, JSON_THROW_ON_ERROR));
				$this->notices->append(self::NOTICE, $changes);
				return true;
			});
		return $applied;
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
		$raw = $this->config->getAppValue(GrantPolicy::APP, self::APPLIED_KEY, '[]');
		$ids = json_decode($raw, true);
		if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_string') !== $ids) {
			throw new PolicyUnavailable('Applied grant folds are unreadable');
		}
		return $ids;
	}

	/**
	 * The stored individual values of every source of the pending folds, and the groups holding any of them.
	 *
	 * @param list<GrantFold> $pending folds to apply
	 * @return array{users: array<string, array<string, string>>, groups: list<string>} raw values by uid and key; group ids
	 * @throws PolicyUnavailable when a group row is malformed or the storage fails
	 */
	private function found(array $pending): array {
		$users = [];
		$groups = [];
		foreach ($pending as $fold) {
			foreach ($fold->sources() as $operation) {
				$key = 'grant_' . $fold->module . '_' . $operation;
				foreach ($this->userConfig->getValuesByUsers(GrantPolicy::APP, $key) as $uid => $value) {
					$users[(string)$uid][$key] = (string)$value;
				}
				try {
					array_push($groups, ...$this->groups->groupsGranting($fold->module, $operation));
				} catch (\UnexpectedValueException|\OCP\DB\Exception $e) {
					throw new PolicyUnavailable('Cannot read group grants', previous: $e);
				}
			}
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
	 * @param GrantFold $fold the fold
	 * @param array<string, array<string, string>> $users raw values by uid and key, read under the mutex
	 * @return list<array> review entries of the users
	 */
	private function users(GrantFold $fold, array $users): array {
		$changes = [];
		$prefix = 'grant_' . $fold->module . '_';
		foreach ($users as $uid => $values) {
			$raw = [];
			foreach ($fold->sources() as $operation) {
				$raw[$operation] = $values[$prefix . $operation] ?? null;
			}
			if (array_filter($raw, static fn (?string $value): bool => $value !== null) === []) {
				continue;
			}
			$outcome = $fold->individual($uid, $raw);
			foreach ($outcome['values'] as $operation => $value) {
				$stored = $values[$prefix . $operation] ?? null;
				if ($value === null && $stored !== null) {
					$this->config->deleteUserValue($uid, GrantPolicy::APP, $prefix . $operation);
				} elseif ($value !== null && $value !== $stored) {
					$this->config->setUserValue($uid, GrantPolicy::APP, $prefix . $operation, $value);
				}
			}
			foreach ($fold->stale() as $operation) {
				if (isset($values[$prefix . $operation])) {
					$this->config->deleteUserValue($uid, GrantPolicy::APP, $prefix . $operation);
				}
			}
			array_push($changes, ...$outcome['changes']);
		}
		return $changes;
	}

	/**
	 * @param GrantFold $fold the fold
	 * @return list<array> review entries of the groups
	 * @throws PolicyUnavailable when a group row is malformed: nothing of the fold is written
	 */
	private function groups(GrantFold $fold): array {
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
			array_push($changes, ...$outcome['changes']);
		}
		return $changes;
	}
}
