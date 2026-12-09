<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use LogicException;

/**
 * How the stored policies of one resulting operation are computed from the operations folded into it.
 *
 * Two modes, both decided per rule by the administrator-approved plan:
 *
 * - ALL (strict conjunction): the result is allowed at a policy level only when every source was allowed at that
 *   level. Nobody gains access; a policy that had some but not all of the sources loses the result and is listed for
 *   review. Individual values combine in three states: every source '1' gives '1'; any source with another stored
 *   value ('0', or an invalid value, which already resolved as a deny) gives '0'; anything else (a mix of '1' and
 *   absent, or all absent) gives absent, so the user inherits the result from the groups and the default, which are
 *   themselves never wider than the conjunction of the sources.
 * - BASE (base operation governs): the result keeps exactly the stored policy of $base, and the other sources are
 *   absorbed. A policy that allows the base gains what the absorbed operations allowed; that gain is never silent,
 *   every such policy is listed with the note of the rule.
 *
 * The default is code, not stored data. A rule whose resulting default would be wider than its sources' must say so
 * with $defaultWidens, which lists that default in the review with its note; otherwise the fold refuses to run.
 */
final readonly class FoldRule {
	/** Strict conjunction of the sources. */
	public const ALL = 'all';
	/** The stored policy of the base source, the others absorbed. */
	public const BASE = 'base';

	/**
	 * @param string $result resulting operation, present in the current catalog
	 * @param non-empty-list<string> $sources operations folded into it, including the result itself when it existed before
	 * @param string $mode ALL or BASE
	 * @param string|null $base the governing source in BASE mode; null in ALL mode
	 * @param string|null $note review note key of what the result now also covers (GrantFold::NOTES), when it widens
	 * @param bool $defaultWidens whether the code default of the result is approved to be wider than its sources'
	 * @throws LogicException for an inconsistent rule
	 */
	public function __construct(
		public string $result,
		public array $sources,
		public string $mode,
		public ?string $base = null,
		public ?string $note = null,
		public bool $defaultWidens = false,
	) {
		if ($sources === [] || !array_is_list($sources) || count(array_unique($sources)) !== count($sources)) {
			throw new LogicException('A fold rule needs distinct sources');
		}
		if ($mode === self::ALL ? $base !== null : ($mode !== self::BASE || $base === null || !in_array($base, $sources, true))) {
			throw new LogicException('A fold rule needs a valid mode and base');
		}
	}

	/**
	 * Three-state combination of the stored individual values of the sources.
	 *
	 * @param array<string, string|null> $raw stored value by source operation, null when absent
	 * @return string|null the value to store for the result, null for absent
	 */
	public function individual(array $raw): ?string {
		if ($this->mode === self::BASE) {
			return $raw[$this->base] ?? null;
		}
		$allowed = 0;
		foreach ($this->sources as $source) {
			$value = $raw[$source] ?? null;
			if ($value === '1') {
				++$allowed;
			} elseif ($value !== null) {
				return '0';
			}
		}
		return $allowed === count($this->sources) ? '1' : null;
	}

	/**
	 * @param list<string> $held operations of the module a group grants before the fold, known or not
	 * @return bool whether the group grants the result after the fold
	 */
	public function group(array $held): bool {
		if ($this->mode === self::BASE) {
			return in_array($this->base, $held, true);
		}
		return array_diff($this->sources, $held) === [];
	}

	/**
	 * @param array<string, bool> $defaults code default of each source before the fold
	 * @return bool what the result would have by default after the fold, under this rule
	 */
	public function folded(array $defaults): bool {
		if ($this->mode === self::BASE) {
			return $defaults[$this->base];
		}
		return !in_array(false, array_intersect_key($defaults, array_flip($this->sources)), true);
	}

	/**
	 * @param callable(string): bool $allowed whether a source was allowed at the policy level being folded
	 * @return list<string> sources that were not allowed there, the capability the result adds or required
	 */
	public function missing(callable $allowed): array {
		return array_values(array_filter($this->sources, static fn (string $source): bool => !$allowed($source)));
	}
}
