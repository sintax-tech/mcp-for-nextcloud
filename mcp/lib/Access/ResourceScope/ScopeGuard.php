<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScope, GroupScopeReader};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Resolution\ScopeResolution;
use Throwable;

/**
 * The resource scope of one user for one operation (contract B.5), separate from the VisibilityGuard. The modes and
 * items are read once, when the PolicyOperationContext is assembled, and never again during that operation. A scope
 * only narrows: it is evaluated after the operation's grant and before the exclusion tags and the native ACL, and
 * selecting a resource never grants access to it.
 *
 * A failed read, a digest collision or an inconsistent row included, makes every scope module unavailable for the
 * operation, with the storage unavailability of the group plan; it is never read as "unrestricted". Modules without a
 * scope (decision D1) are unaffected. Nothing here is stamped into a credential: the next operation reads again.
 */
final class ScopeGuard {
	/**
	 * @param array<string, array{policyRev:string, items:list<string>}>|null $scopes restricted modules; null when
	 *        the read failed
	 * @param list<GroupScope> $groups Independent predicates of the fresh native membership.
	 */
	private function __construct(private ?array $scopes, private array $groups = []) {}

	/**
	 * @param ResourceScopeMapper $mapper scope storage
	 * @param string|null $uid user of the operation; null for an account that does not exist, which has no scope
	 * @param GroupScopeReader|null $groups Group storage reader; required when membership is nonempty.
	 * @param list<string> $gids Fresh native membership of this operation.
	 * @return self the scope as read now, or an unavailable one when the read failed
	 */
	public static function read(ResourceScopeMapper $mapper, ?string $uid, ?GroupScopeReader $groups = null, array $gids = []): self {
		if ($uid === null) {
			return new self([]);
		}
		try {
			if ($gids !== [] && $groups === null) {
				throw new PolicyUnavailable('Group scope reader unavailable');
			}
			return new self($mapper->forUser($uid), $groups?->read($gids) ?? []);
		} catch (Throwable) {
			return new self(null);
		}
	}

	/**
	 * @param string $module any catalog module
	 * @return ScopeResolution unrestricted for a module without scope or without a mode row; unavailable for a scope
	 *         module whose read failed
	 */
	public function resolution(string $module): ScopeResolution {
		if (!in_array($module, ResourceScopeMapper::MODULES, true)) {
			return new ScopeResolution(ScopeResolution::UNRESTRICTED);
		}
		if ($this->scopes === null) {
			return new ScopeResolution(ScopeResolution::UNAVAILABLE);
		}
		$sets = $this->sets($module);
		if ($sets === []) {
			return new ScopeResolution(ScopeResolution::UNRESTRICTED);
		}
		// Files selections name ancestors, so these are candidate roots only. allows() applies every predicate.
		$items = match ($module) {
			'files' => array_values(array_unique(array_merge(...$sets))),
			'mail' => array_reduce(array_slice($sets, 1), CompositeIdentity::intersect(...), CompositeIdentity::intersect($sets[0], $sets[0])),
			default => array_values(array_reduce(array_slice($sets, 1), static fn (array $ids, array $set): array => array_intersect($ids, $set), $sets[0])),
		};
		return new ScopeResolution(ScopeResolution::RESTRICTED, $items, $this->scopes[$module]['policyRev'] ?? null);
	}

	/**
	 * @param string $module Scope family.
	 * @return list<string>|null Candidate roots for Files, exact allowed IDs otherwise; null when unrestricted.
	 * @throws PolicyUnavailable When the snapshot could not read the policy.
	 */
	public function items(string $module): ?array {
		$resolution = $this->resolution($module);
		return match ($resolution->mode) {
			ScopeResolution::UNRESTRICTED => null,
			ScopeResolution::RESTRICTED => $resolution->items,
			default => throw new PolicyUnavailable('Resource scope unavailable'),
		};
	}

	/**
	 * Canonical conjunctive sets for a plan fingerprint; candidate-root unions cannot represent a narrowing.
	 * @param string $module Scope family.
	 * @return list<list<string>>|null Every independent set, ordered without changing its predicate; null when unrestricted.
	 * @throws PolicyUnavailable When the scope cannot be read.
	 */
	public function predicates(string $module): ?array {
		if ($this->items($module) === null) {
			return null;
		}
		$sets = $this->sets($module);
		foreach ($sets as &$set) {
			sort($set, SORT_STRING);
		}
		unset($set);
		usort($sets, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
		return $sets;
	}

	/**
	 * Whether a resource is inside the scope. For Files a node is inside when it or any ancestor, in the mounted or
	 * the owner's chain, is an item: the caller passes every candidate id and one match is enough.
	 *
	 * @param string $module any catalog module
	 * @param list<string> $resourceIds canonical family identities; Mail account:<n> or mailbox:<account>:<mailbox> is evaluated by its chain; Files uses resource and ancestor decimal ids
	 * @return bool true when unrestricted or when every selection matches a candidate; false otherwise, including an empty list
	 * @throws PolicyUnavailable when the scope of the module could not be read
	 */
	public function allows(string $module, array $resourceIds): bool {
		$resolution = $this->resolution($module);
		if ($resolution->mode === ScopeResolution::UNAVAILABLE) {
			throw new PolicyUnavailable('Resource scope unavailable');
		}
		if ($resolution->mode === ScopeResolution::UNRESTRICTED) {
			return true;
		}
		if ($module === 'mail') {
			// One actual candidate chain must satisfy every independent selection; never combine different resources.
			foreach ($resourceIds as $id) {
				$chain = is_string($id) ? CompositeIdentity::chain($id) : [];
				$admitted = $chain !== [];
				foreach ($this->sets($module) as $set) {
					if (array_intersect($chain, $set) === []) { $admitted = false; break; }
				}
				if ($admitted) { return true; }
			}
			return false;
		}
		foreach ($this->sets($module) as $set) {
			$matched = false;
			foreach ($resourceIds as $id) {
				if (is_string($id) && in_array($id, $set, true)) {
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $module Scope family.
	 * @return list<list<string>> Conjunctive selections; empty set denies.
	 */
	private function sets(string $module): array {
		$sets = isset($this->scopes[$module]) ? [$this->scopes[$module]['items']] : [];
		foreach ($this->groups as $scope) {
			if ($scope->module === $module) {
				$sets[] = $scope->items;
			}
		}
		return $sets;
	}
}
