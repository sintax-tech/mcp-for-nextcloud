<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Access\Excluding\CollectionExclusionSnapshot;
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Whether a native Deck object, as Deck names it in its notifications (a board or a card), is inside the caller's
 * Deck board scope and current card protections. Declared here so another module can ask without naming Deck; the Deck module binds it
 * through its Registration and no generic answer exists without that binding.
 */
interface DeckObjectScope {
	/**
	 * @param string $userId authenticated caller
	 * @param string $objectType native object type, 'board' or 'card'; any other type is never inside a restricted scope
	 * @param string $objectId native object id as Deck stores it
	 * @param CollectionExclusionSnapshot|null $snapshot Validated exclusion snapshot of this operation; null rereads for a standalone call.
	 * @param CardProtectionSnapshot|null $cards Immutable batch facts; null reads the mandatory item port.
	 * @return bool Whether current collection scope and item rules permit this opaque native origin
	 * @throws PolicyUnavailable when the scope, or the object's board, cannot be read
	 */
	public function allows(string $userId, string $objectType, string $objectId, ?CollectionExclusionSnapshot $snapshot = null, ?CardProtectionSnapshot $cards = null): bool;
}
