<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventRuleNativeContext;
use OCA\Mcp\Access\Excluding\Facade\FacadeProjection;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCA\Mcp\Db\IdentityKey;
use Throwable;

/** One read participant in the existing policy engine; native facts are prepared by the facade before this call. */
final class ItemProtectionSnapshotReader {
	/** @var array<string,ItemProtectionReadProvider> Complete code-bound family set. */
	private array $providers = [];

	/**
	 * @param PolicyExecutionContract $execution Existing shared PolicyWriter execution, never a second engine.
	 * @param list<ItemProtectionReadProvider> $providers Complete explicit code bindings, without optional fallbacks.
	 * @throws PolicyUnavailable Missing, duplicate or unknown families.
	 */
	public function __construct(private PolicyExecutionContract $execution, array $providers) {
		if (!array_is_list($providers)) {
			throw new PolicyUnavailable();
		}
		foreach ($providers as $provider) {
			if (!$provider instanceof ItemProtectionReadProvider) {
				throw new PolicyUnavailable();
			}
			$family = $provider->family();
			if (!in_array($family, ['card', 'event', 'occurrence'], true) || isset($this->providers[$family])) {
				throw new PolicyUnavailable();
			}
			$this->providers[$family] = $provider;
		}
		if (count($this->providers) !== 3) {
			throw new PolicyUnavailable('Item protection family unavailable');
		}
	}

	/**
	 * @param string $actorId Enabled session actor, revalidated by the facade before reading.
	 * @param list<PersonalMarkTarget> $targets At most 50 exact targets; empty for listing.
	 * @param array<string,EventRuleNativeContext> $contexts Native Calendar facts prepared outside this mutex.
	 * @return array{revision:string,entries:array,marks:array,status:array} Globally ordered complete projections before pagination.
	 * @throws InvalidArgumentException Invalid target list or bounds, before local policy reads.
	 * @throws PolicyUnavailable Incomplete, malformed or revision-divergent participant; no partial data.
	 */
	public function read(string $actorId, array $targets = [], array $contexts = []): array {
		IdentityKey::user($actorId);
		if (!array_is_list($targets) || count($targets) > 50) {
			throw new InvalidArgumentException('Invalid targets');
		}
		$groups = ['card' => [], 'event' => [], 'occurrence' => []];
		$keys = [];
		foreach ($targets as $target) {
			if (!$target instanceof PersonalMarkTarget || !isset($groups[$target->kind]) || isset($keys[$target->key()])) {
				throw new InvalidArgumentException('Invalid target');
			}
			$groups[$target->kind][] = $target;
			$keys[$target->key()] = true;
		}
		try {
			return $this->execution->underMutex(function () use ($actorId, $groups, $contexts): array {
				$result = ['revision' => null, 'entries' => [], 'marks' => [], 'status' => []];
				$ids = $markIds = [];
				foreach ($this->providers as $family => $provider) {
					$familyKeys = array_fill_keys(array_map(static fn (PersonalMarkTarget $t): string => $t->key(), $groups[$family]), true);
					$view = $provider->snapshot($actorId, $groups[$family], array_intersect_key($contexts, $familyKeys));
					$this->validate($view, $family, $familyKeys);
					$result['revision'] ??= $view['revision'];
					if ($result['revision'] !== $view['revision']) {
						throw new PolicyUnavailable();
					}
					foreach (['entries' => &$ids, 'marks' => &$markIds] as $field => &$seen) {
						foreach ($view[$field] as $row) {
							if (isset($seen[$row['id']])) {
								throw new PolicyUnavailable();
							}
							$seen[$row['id']] = true;
						}
					}
					unset($seen);
					array_push($result['entries'], ...$view['entries']);
					array_push($result['marks'], ...$view['marks']);
					$result['status'] += $view['status'];
				}
				foreach (['entries', 'marks'] as $field) {
					usort($result[$field], static fn (array $a, array $b): int => ($b['createdAt'] <=> $a['createdAt']) ?: strcmp($a['id'], $b['id']));
				}
				return $result;
			});
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable) {
			throw new PolicyUnavailable('Item protection snapshot unavailable');
		}
	}

	/**
	 * @param array $view Complete participant result.
	 * @param string $family Bound family.
	 * @param array<string,true> $keys Exact requested status keys.
	 * @return void Enforces opacity and completeness for every participant.
	 * @throws PolicyUnavailable Malformed projection, with no private details.
	 */
	private function validate(array $view, string $family, array $keys): void {
		if (!is_string($view['revision'] ?? null) || preg_match('/^(0|[1-9][0-9]*)$/D', $view['revision']) !== 1
			|| !is_array($view['entries'] ?? null) || !array_is_list($view['entries']) || !is_array($view['marks'] ?? null)
			|| !array_is_list($view['marks']) || !is_array($view['status'] ?? null)) {
			throw new PolicyUnavailable();
		}
		foreach ($view['entries'] as $entry) {
			if (!is_array($entry) || array_keys($entry) !== ['id', 'type', 'rules', 'createdAt'] || !is_string($entry['id'])
				|| $entry['id'] === '' || !is_string($entry['type']) || FacadeProjection::family($entry['type']) !== $family
				|| !is_int($entry['rules']) || $entry['rules'] < 1 || !is_int($entry['createdAt']) || $entry['createdAt'] < 0) {
				throw new PolicyUnavailable();
			}
		}
		foreach ($view['marks'] as $mark) {
			if (!is_array($mark) || !is_string($mark['id'] ?? null) || $mark['id'] === ''
				|| !is_int($mark['createdAt'] ?? null) || $mark['createdAt'] < 0) {
				throw new PolicyUnavailable();
			}
			FacadeProjection::mark($mark, $family);
		}
		if (array_diff_key($view['status'], $keys) !== [] || array_diff_key($keys, $view['status']) !== []) {
			throw new PolicyUnavailable();
		}
		foreach ($view['status'] as $status) {
			if (!is_array($status) || array_keys($status) !== ['markedByYou', 'protectedByAdministrator']
				|| !is_bool($status['markedByYou']) || !is_bool($status['protectedByAdministrator'])) {
				throw new PolicyUnavailable();
			}
		}
	}
}
