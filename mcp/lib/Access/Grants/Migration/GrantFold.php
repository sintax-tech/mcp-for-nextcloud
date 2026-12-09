<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use LogicException;
use OCA\Mcp\Access\Grants\GrantPolicy;

/**
 * One fold of the stored grants of one module: which old operations become which current one (FoldRule), and which
 * old operations simply disappear. Pure computation over the three policy levels, with the review entries each level
 * produces; GrantFoldRunner reads and writes the storage.
 *
 * Review entries say, per policy, what changed: 'widened' (the policy now allows more than before, with the note of
 * the rule), 'lost' (an individual Allow, a group grant or a default the fold could not keep; the user now inherits
 * the result) and 'denied' (an individual Deny of a source now denies the whole result individually). Every effective
 * loss of a user traces back to one of these entries: their own individual value, one of their groups, or the default.
 * Every entry is array{scope:string, subject:?string, module:string, operation:string, change:string, note:?string,
 * missing:list<string>}, where missing names the sources the policy did not allow (or, for 'denied', denied).
 */
final readonly class GrantFold {
	/** Policy level of a review entry. */
	public const DEFAULT = 'default';
	public const GROUP = 'group';
	public const USER = 'user';
	/** Kind of a review entry. */
	public const WIDENED = 'widened';
	public const LOST = 'lost';
	public const DENIED = 'denied';

	/**
	 * @param string $id stable identity of this fold, recorded once applied (lowercase, digits, '.', '-')
	 * @param string $module catalog module
	 * @param list<FoldRule> $rules one per resulting operation
	 * @param list<string> $removed old operations that disappear without becoming any result
	 * @throws LogicException when a result is outside the catalog, a stale operation is still in it, or a default
	 *     would widen without being declared
	 */
	public function __construct(public string $id, public string $module, public array $rules, public array $removed = []) {
		if (preg_match('/^[a-z0-9][a-z0-9.-]{0,39}$/D', $id) !== 1) {
			throw new LogicException('Invalid fold id');
		}
		$results = [];
		foreach ($rules as $rule) {
			if (!$rule instanceof FoldRule || !GrantPolicy::inCatalog($module, $rule->result) || isset($results[$rule->result])) {
				throw new LogicException('Fold results must be distinct catalog operations');
			}
			$results[$rule->result] = true;
		}
		foreach ($this->stale() as $operation) {
			if (GrantPolicy::inCatalog($module, $operation)) {
				throw new LogicException('A folded operation is still in the catalog');
			}
		}
		$this->defaults();
	}

	/** @return list<string> every old operation this fold reads, results included */
	public function sources(): array {
		$all = $this->removed;
		foreach ($this->rules as $rule) {
			array_push($all, ...$rule->sources);
		}
		return array_values(array_unique($all));
	}

	/** @return list<string> old operations whose stored policy is removed: sources and removed ones that are no result */
	public function stale(): array {
		$results = array_map(static fn (FoldRule $rule): string => $rule->result, $this->rules);
		return array_values(array_diff($this->sources(), $results));
	}

	/**
	 * @param string $uid the user
	 * @param array<string, string|null> $raw stored individual value of every source, null when absent
	 * @return array{values: array<string, string|null>, changes: list<array>} value to store for each result (null
	 *     removes it) and the review entries of this user
	 */
	public function individual(string $uid, array $raw): array {
		$values = $changes = [];
		foreach ($this->rules as $rule) {
			$value = $rule->individual($raw);
			$values[$rule->result] = $value;
			$missing = $rule->missing(static fn (string $source): bool => ($raw[$source] ?? null) === '1');
			$any = count($missing) < count($rule->sources);
			// A stored Allow of a source that the result cannot keep, or a result inherited before that a stored
			// Deny of another source now denies: the user may have had it through a group or the default.
			$denies = $value === '0' && ($any || (in_array($rule->result, $rule->sources, true) && ($raw[$rule->result] ?? null) === null));
			if ($rule->mode === FoldRule::BASE && $value === '1' && $missing !== []) {
				$changes[] = $this->change(self::USER, $uid, $rule, self::WIDENED, $missing);
			} elseif ($rule->mode === FoldRule::ALL && $any && $value === null) {
				$changes[] = $this->change(self::USER, $uid, $rule, self::LOST, $missing);
			} elseif ($rule->mode === FoldRule::ALL && $denies) {
				// The sources whose stored Deny (or invalid value) now denies the whole result.
				$denying = $rule->missing(static fn (string $source): bool => in_array($raw[$source] ?? null, [null, '1'], true));
				$changes[] = $this->change(self::USER, $uid, $rule, self::DENIED, $denying);
			}
		}
		return ['values' => $values, 'changes' => $changes];
	}

	/**
	 * @param string $gid the group
	 * @param list<string> $held operations of this module the group grants before the fold, known or not
	 * @return array{grants: list<string>, changes: list<array>} results the group grants after the fold, and its review entries
	 */
	public function group(string $gid, array $held): array {
		$grants = $changes = [];
		foreach ($this->rules as $rule) {
			$granted = $rule->group($held);
			if ($granted) {
				$grants[] = $rule->result;
			}
			$missing = $rule->missing(static fn (string $source): bool => in_array($source, $held, true));
			if ($rule->mode === FoldRule::BASE && $granted && $missing !== []) {
				$changes[] = $this->change(self::GROUP, $gid, $rule, self::WIDENED, $missing);
			} elseif ($rule->mode === FoldRule::ALL && !$granted && count($missing) < count($rule->sources)) {
				$changes[] = $this->change(self::GROUP, $gid, $rule, self::LOST, $missing);
			}
		}
		return ['grants' => $grants, 'changes' => $changes];
	}

	/**
	 * Compares the code default of each result with what the rule makes of its sources' defaults.
	 *
	 * @return list<array> review entries of the default policy
	 * @throws LogicException when a default widens without the rule declaring it
	 */
	public function defaults(): array {
		$changes = [];
		foreach ($this->rules as $rule) {
			$defaults = [];
			foreach ($rule->sources as $source) {
				$defaults[$source] = GrantPolicy::defaultGranted($this->module, $source);
			}
			$now = GrantPolicy::defaultGranted($this->module, $rule->result);
			$folded = $rule->folded($defaults);
			$missing = $rule->missing(static fn (string $source): bool => $defaults[$source]);
			if ($now && !$folded && !$rule->defaultWidens) {
				throw new LogicException('A fold would widen a default without declaring it');
			}
			if ($now && $missing !== []) {
				$changes[] = $this->change(self::DEFAULT, null, $rule, self::WIDENED, $missing);
			} elseif (!$now && count($missing) < count($rule->sources)) {
				$changes[] = $this->change(self::DEFAULT, null, $rule, self::LOST, $missing);
			}
		}
		return $changes;
	}

	/**
	 * @param list<string> $missing sources the policy did not allow
	 * @return array{scope:string, subject:?string, module:string, operation:string, change:string, note:?string, missing:list<string>}
	 */
	private function change(string $scope, ?string $subject, FoldRule $rule, string $change, array $missing): array {
		return ['scope' => $scope, 'subject' => $subject, 'module' => $this->module, 'operation' => $rule->result,
			'change' => $change, 'note' => $change === self::WIDENED ? $rule->note : null, 'missing' => $missing];
	}
}
