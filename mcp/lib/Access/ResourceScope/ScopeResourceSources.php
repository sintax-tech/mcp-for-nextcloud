<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;

/**
 * The enumeration source of each scope family (SC-0). Only families of ScopeFamilies are accepted, and a family
 * without a source fails closed: there is no generic or permissive fallback.
 */
final class ScopeResourceSources {
	/** @var array<string, ScopeResourceSource> */
	private array $sources = [];

	/**
	 * @param array<string, ScopeResourceSource> $sources source by scope module
	 * @throws InvalidArgumentException for a source bound to a module outside ScopeFamilies
	 */
	public function __construct(array $sources) {
		foreach ($sources as $module => $source) {
			ScopeFamilies::for((string)$module);
			$this->sources[(string)$module] = $source;
		}
	}

	/**
	 * @param string $module scope module
	 * @return ScopeResourceSource the module's source
	 * @throws InvalidArgumentException for an unknown module or a family without a source
	 */
	public function for(string $module): ScopeResourceSource {
		ScopeFamilies::for($module);
		return $this->sources[$module] ?? throw new InvalidArgumentException('Invalid scope module');
	}
}
