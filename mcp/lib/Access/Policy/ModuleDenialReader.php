<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

use OCA\Mcp\Access\Grants\ModuleDenial;

/** Reads a whole-module veto from the same policy snapshot used to resolve grants. */
final class ModuleDenialReader {
	/**
	 * @param array<string,array{present:bool,value?:mixed}> $raw preferences captured for the actor
	 * @param string $module catalog module
	 * @return bool whether the denial key is present, including when its stored value is unexpected
	 */
	public static function denied(array $raw, string $module): bool {
		return ($raw[ModuleDenial::key($module)]['present'] ?? false) === true;
	}
}
