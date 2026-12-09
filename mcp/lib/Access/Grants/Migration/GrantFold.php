<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use LogicException;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;

/**
 * One fold of the stored grants of one module: which old operations become which current one (FoldRule) and which
 * simply disappear. Pure computation, per subject, over the effective access the resolver gave before the fold: an
 * individual value, else a granting group, else the OLD default of the source ($oldDefaults, since a folded operation
 * is no longer in the catalog). GrantFoldRunner reads and writes the storage.
 *
 * For a group: the result row is kept or added when the rule holds over what the group granted plus the old defaults
 * (a group that granted only an absorbed or a stricter source still gave its members the default of the others), and
 * never added where the new default already gives it. A group never denies, so its row can only give its members what
 * their own effective access already met. For a user: the value that makes the new effective access equal the rule
 * over the old one, keeping a stored Allow that still holds, turning a stored Deny of any source into
 * a Deny of the result (so a later group grant cannot reach it), and storing nothing else when groups
 * and default already give the right answer. An invalid stored value counts as a Deny, as the resolver reads it.
 *
 * Review entries, every one array{scope, subject, module, operation, change, note, missing, covered}:
 * 'widened' (the subject now allows more: missing are the sources it did not allow, note says what), 'lost' (ALL: some
 * but not every source was allowed; missing are the others. BASE: the base allowed access but an explicit Deny
 * prevents it; missing lists the explicitly denied sources), 'absorbed' (BASE: an absorbed source was allowed but the
 * base was not; covered names it, missing the base) and 'kept' (a user now carries an individual value so the fold
 * keeps exactly what they had through several groups or a default that changed).
 *
 * In preset mode, group() and user() delegate to PresetGrantFold to preserve existing access when a preset expands.
 * No operations are removed, so stale() returns an empty list. User resolution uses the grants held before the fold
 * and ignores $heldAfter.
 */
final readonly class GrantFold {
	/** Policy level of a review entry. */
	public const DEFAULT = 'default';
	public const GROUP = 'group';
	public const USER = 'user';
	/** Kind of a review entry. */
	public const WIDENED = 'widened';
	public const LOST = 'lost';
	public const ABSORBED = 'absorbed';
	public const KEPT = 'kept';

	/**
	 * @param string $id stable identity of this fold, recorded once applied (lowercase, digits, '.', '-')
	 * @param string $module catalog module
	 * @param list<FoldRule> $rules one per resulting operation
	 * @param array<string, bool> $oldDefaults default of every source before the fold, exactly the sources
	 * @param list<string> $removed old operations that disappear without becoming any result
	 * @param ?PresetGrantFold $preset safeguard an expanded preset without merging any operations
	 * @throws LogicException when a result is outside the catalog, a stale operation is still in it, an old default is
	 *     missing, or a default would narrow, or widen without being declared
	 */
	public function __construct(public string $id, public string $module, public array $rules, public array $oldDefaults, public array $removed = [], public ?PresetGrantFold $preset = null) {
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
		$sources = $this->sources();
		sort($sources);
		$declared = array_keys($oldDefaults);
		sort($declared);
		if ($sources !== $declared || array_filter($oldDefaults, 'is_bool') !== $oldDefaults) {
			throw new LogicException('Every source needs its old default');
		}
		if ($preset !== null && ($rules !== [] || $removed !== [] || array_diff($sources, GrantCatalog::CATALOG[$module] ?? []) !== [])) {
			throw new LogicException('A preset fold can only read current operations');
		}
		foreach ($rules as $rule) {
			$now = $this->newDefault($rule);
			$folded = $rule->target(fn (string $source): bool => $oldDefaults[$source]);
			if ($now !== $folded && !($now && $rule->defaultWidens)) {
				throw new LogicException($now ? 'A fold would widen a default without declaring it' : 'A fold would narrow a default');
			}
			if ($rule->defaultWidens && $now === $folded) {
				throw new LogicException('A declared default widening must widen');
			}
		}
	}

	/** @return list<string> every old operation this fold reads, results included */
	public function sources(): array {
		$all = $this->removed;
		foreach ($this->rules as $rule) {
			array_push($all, ...$rule->sources);
		}
		return array_values(array_unique([...$all, ...($this->preset?->sources() ?? [])]));
	}

	/** @return list<string> old operations whose stored policy is removed: sources and removed ones that are no result */
	public function stale(): array {
		$results = $this->preset?->sources() ?? array_map(static fn (FoldRule $rule): string => $rule->result, $this->rules);
		return array_values(array_diff($this->sources(), $results));
	}

	/** @return list<array> review entries of the default policy */
	public function defaults(): array {
		$changes = [];
		foreach ($this->rules as $rule) {
			$old = fn (string $source): bool => $this->oldDefaults[$source];
			$this->compare($changes, self::DEFAULT, null, $rule, $old, $this->newDefault($rule));
		}
		return $changes;
	}

	/**
	 * @param string $gid the group
	 * @param list<string> $held operations of this module the group granted before the fold, known or not
	 * @return array{grants: list<string>, changes: list<array>} results the group grants after the fold, and its review entries
	 */
	public function group(string $gid, array $held): array {
		if ($this->preset !== null) {
			return ['grants' => $held, 'changes' => $this->preset->group($gid, $held)];
		}
		$grants = $changes = [];
		foreach ($this->rules as $rule) {
			$allowed = fn (string $source): bool => in_array($source, $held, true) || $this->sourceDefault($rule, $source);
			$target = $rule->target($allowed);
			if ($target && (in_array($rule->result, $held, true) || !$this->newDefault($rule))) {
				$grants[] = $rule->result;
			}
			if (array_intersect($rule->sources, $held) !== []) {
				$this->compare($changes, self::GROUP, $gid, $rule, $allowed, $target);
			}
		}
		return ['grants' => $grants, 'changes' => $changes];
	}

	/**
	 * @param string $uid the user
	 * @param array<string, string|null> $raw stored individual value of every source, null when absent
	 * @param list<list<string>> $heldBefore what each granting group of the user (trusted, active) granted in this module before
	 * @param list<list<string>> $heldAfter what the same groups grant after a rule-based fold, in the same order;
	 *     ignored in preset mode
	 * @return array{values: array<string, string|null>, changes: list<array>} value to store for each result, null for
	 *     none, and the review entries of this user
	 */
	public function user(string $uid, array $raw, array $heldBefore, array $heldAfter): array {
		if ($this->preset !== null) {
			return $this->preset->user($uid, $raw, $this->oldDefaults, $heldBefore);
		}
		$values = $changes = [];
		$keyed = array_filter($raw, static fn (?string $value): bool => $value !== null) !== [];
		foreach ($this->rules as $rule) {
			$allowed = function (string $source) use ($raw, $heldBefore, $rule): bool {
				$value = $raw[$source] ?? null;
				if ($value !== null) {
					return $value === '1';
				}
				foreach ($heldBefore as $held) {
					if (in_array($source, $held, true)) {
						return true;
					}
				}
				return $this->sourceDefault($rule, $source);
			};
			$oldTarget = $rule->target($allowed);
			$denials = array_values(array_filter($rule->sources,
				static fn (string $source): bool => !in_array($raw[$source] ?? null, [null, '1'], true)));
			$target = $oldTarget && $denials === [];
			$inherits = $this->newDefault($rule);
			foreach ($heldAfter as $held) {
				$inherits = $inherits || in_array($rule->result, $held, true);
			}
			$stored = in_array($rule->result, $rule->sources, true) ? ($raw[$rule->result] ?? null) : null;
			$explicit = $rule->target(static fn (string $source): bool => ($raw[$source] ?? null) === '1');
			// Preserve every explicitly denied source, including absorbed BASE sources. An absent source still follows
			// the fold rule, and a group grant added later cannot override a stored Deny.
			$value = match (true) {
				$denials !== [] => '0',
				$target && ($stored === '1' || $explicit) => '1',
				$inherits === $target => null,
				default => $target ? '1' : '0',
			};
			$values[$rule->result] = $value;
			if ($oldTarget && $denials !== []) {
				$changes[] = $this->change(self::USER, $uid, $rule, self::LOST, $denials, []);
			} elseif ($keyed) {
				$this->compare($changes, self::USER, $uid, $rule, $allowed, $target);
			} elseif ($value !== null) {
				$changes[] = $this->change(self::USER, $uid, $rule, self::KEPT, [], []);
			}
		}
		return ['values' => $values, 'changes' => $changes];
	}

	/** @return bool the code default of the result now */
	private function newDefault(FoldRule $rule): bool {
		return GrantPolicy::defaultGranted($this->module, $rule->result);
	}

	/** @return bool what a source left to the default gave: its old default, or the declared wider new one */
	private function sourceDefault(FoldRule $rule, string $source): bool {
		return $this->oldDefaults[$source] || ($rule->defaultWidens && $this->newDefault($rule));
	}

	/**
	 * Appends what the fold changes for one subject: a gain, a strict loss or what an absorbed source gave.
	 *
	 * @param list<array> $changes entries so far
	 * @param \Closure(string): bool $allowed effective access of the subject to each source before the fold
	 * @param bool $after effective access of the subject to the result after the fold
	 */
	private function compare(array &$changes, string $scope, ?string $subject, FoldRule $rule, \Closure $allowed, bool $after): void {
		$denied = $rule->denied($allowed);
		if ($after && $denied !== []) {
			$changes[] = $this->change($scope, $subject, $rule, self::WIDENED, $denied, []);
		} elseif (!$after && $rule->mode === FoldRule::ALL && count($denied) < count($rule->sources)) {
			$changes[] = $this->change($scope, $subject, $rule, self::LOST, $denied, []);
		} elseif (!$after && $rule->mode === FoldRule::BASE) {
			$covered = array_values(array_filter($rule->absorbed(), $allowed));
			if ($covered !== []) {
				$changes[] = $this->change($scope, $subject, $rule, self::ABSORBED, [(string)$rule->base], $covered);
			}
		}
	}

	/**
	 * @param list<string> $missing sources the subject did not allow, limited to explicit denials for a BASE loss
	 * @param list<string> $covered absorbed sources whose access the subject lost
	 * @return array{scope:string, subject:?string, module:string, operation:string, change:string, note:?string, missing:list<string>, covered:list<string>}
	 */
	private function change(string $scope, ?string $subject, FoldRule $rule, string $change, array $missing, array $covered): array {
		return ['scope' => $scope, 'subject' => $subject, 'module' => $this->module, 'operation' => $rule->result,
			'change' => $change, 'note' => $change === self::WIDENED ? $rule->note : null, 'missing' => $missing, 'covered' => $covered];
	}
}
