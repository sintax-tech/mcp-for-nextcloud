<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Platform\Text\VisibleText;
/**
 * A user the caller is allowed to start a direct conversation with, named the way the user knows them.
 *
 * The display name is what a draft has to show: approving "olá Bob" means something, approving "olá bob" as a
 * raw account id does not.
 */
final class DirectContact {
	/**
	 * Keeps the recipient identity already checked for the caller.
	 * @param string $id native account identifier
	 * @param string $displayName caller-visible account name
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $displayName,
	) {}

	/** @return array{id:string, displayName:string} */
	public function describe(): array {
		return ['id' => $this->id, 'displayName' => VisibleText::markControls($this->displayName)];
	}
}
