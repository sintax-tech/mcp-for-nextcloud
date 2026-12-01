<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

use InvalidArgumentException;

/**
 * The scope families and the typed identity of each one's resource ids (SC-0). The list is a code constant: a family
 * enters only with the ticket that wires all of its consumers, and an unknown module never resolves, so a stored row
 * or a command of a family that is not here fails closed. Saving stays gated separately by ScopeActivation.
 */
final class ScopeFamilies {
	/** Identity class by scope module, in the order the matrix shows them (decision D1). */
	public const FAMILIES = [
		'files' => DecimalIdentity::class,
		'calendar' => DecimalIdentity::class,
		'tasks' => DecimalIdentity::class,
		// SC-DK: Deck boards, by their native integer id (Board::getId() in Deck v1.18.5 and v1.19.0).
		'deck' => DecimalIdentity::class,
		// SC-MA: whole own Mail accounts; exact mailbox identities remain closed until SC-MB.
		'mail' => CompositeIdentity::class,
		// SC-TB: native table IDs; view/column/row identities inherit their current table.
		'tables' => DecimalIdentity::class,
		// Notes 6.0.2: folder fileId, never a category name.
		'notes' => DecimalIdentity::class,
		// SC-TK: full native public route tokens, including historical and SIP identities.
		'talk' => TalkTokenIdentity::class,
	];

	/** Not instantiable: a fixed registry. */
	private function __construct() {}

	/** @return list<string> the scope modules, in matrix order */
	public static function modules(): array {
		return array_keys(self::FAMILIES);
	}

	/**
	 * @param string $module scope module
	 * @return ScopeIdentity the identity of the module's resource ids
	 * @throws InvalidArgumentException for a module outside FAMILIES
	 */
	public static function for(string $module): ScopeIdentity {
		$class = self::FAMILIES[$module] ?? throw new InvalidArgumentException('Invalid scope module');
		return new $class();
	}
}
