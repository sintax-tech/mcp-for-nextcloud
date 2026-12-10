<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

use Closure;
use LogicException;

/**
 * How the effective access to one resulting operation follows from the effective access to the operations folded
 * into it, for every subject (the default, a group, a user). Two modes, decided per rule by the approved plan:
 *
 * - ALL (strict conjunction): the result is allowed exactly when every source was effectively allowed. Nobody gains;
 *   a subject that had some but not all of the sources loses the result and is listed for review.
 * - BASE (the base operation governs): the result is allowed exactly when $base was. A subject that had the base gains
 *   what the absorbed sources allowed, and one that had only an absorbed source loses it; both are listed.
 *   An explicit individual Deny on any folded source overrides the base Allow.
 *
 * The default is code. A rule whose new default is wider than the rule applied to the old defaults must say so with
 * $defaultWidens: the widening is then approved for everybody who left the sources to the default (only an explicit
 * individual Deny of a source still denies the result), and it is listed once, as the default.
 */
final readonly class FoldRule {
	/** Strict conjunction of the sources. */
	public const ALL = 'all';
	/** The base source governs, the others are absorbed. */
	public const BASE = 'base';

	/**
	 * @param string $result resulting operation, present in the current catalog
	 * @param non-empty-list<string> $sources operations folded into it, including the result itself when it existed before
	 * @param string $mode ALL or BASE
	 * @param string|null $base the governing source in BASE mode; null in ALL mode
	 * @param string|null $note review note key of what the result now also covers, worded by the admin page
	 * @param bool $defaultWidens whether the new default of the result is approved to be wider than the old defaults allowed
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
	 * @param Closure(string): bool $allowed whether a source was effectively allowed for the subject
	 * @return bool whether the subject must have the result after the fold
	 */
	public function target(Closure $allowed): bool {
		if ($this->mode === self::BASE) {
			return $allowed((string)$this->base);
		}
		foreach ($this->sources as $source) {
			if (!$allowed($source)) {
				return false;
			}
		}
		return true;
	}

	/** @return list<string> sources whose access now follows the base (BASE), none in ALL mode */
	public function absorbed(): array {
		return $this->mode === self::BASE ? array_values(array_diff($this->sources, [$this->base])) : [];
	}

	/**
	 * @param Closure(string): bool $allowed whether a source was effectively allowed for the subject
	 * @return list<string> sources that were not
	 */
	public function denied(Closure $allowed): array {
		return array_values(array_filter($this->sources, static fn (string $source): bool => !$allowed($source)));
	}
}
