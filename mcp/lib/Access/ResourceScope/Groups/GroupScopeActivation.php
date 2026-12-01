<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;

/** Group writes ship for the GS-1 consumers and GS-2 admin flow; there is no configuration override. */
final class GroupScopeActivation {
	/** Families with integrated consumers and the complete group scope editor. */
	public const MODULES = ['files' => true, 'calendar' => true, 'tasks' => true, 'deck' => true];

	/** @param array<string,bool> $active Code-defined activation; only tests pass a different map. */
	public function __construct(private array $active = self::MODULES) {}

	/** @param string $module Candidate family. @return bool Whether a group scope may be saved now. */
	public function isActive(string $module): bool {
		return in_array($module, ScopeFamilies::modules(), true) && ($this->active[$module] ?? false) === true;
	}
}
