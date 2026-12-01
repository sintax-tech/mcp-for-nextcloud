<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Db\PolicyEventsMapper;

/** One internal typed rule: administrative views use the explicit projection rather than serializing this value. */
final readonly class EventExclusionRule {
	/** @param string $id Opaque policy command ID. @param EventRuleIdentity $identity Complete series/occurrence identity.
	 * @param int $createdAt Rule creation, never content time.
	 * @throws InvalidArgumentException For invalid opaque metadata.
	 */
	public function __construct(public string $id, public EventRuleIdentity $identity, public int $createdAt) {
		if (!PolicyEventsMapper::validId($id) || $createdAt < 0) { throw new InvalidArgumentException('Invalid event exclusion rule'); }
	}
}
