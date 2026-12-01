<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Trusted native metadata for reminder origin ambiguity; no event object, title, UID lookup or text heuristic. */
interface EventNotificationSource {
	/** @param string $actor Enabled inbox actor. @return list<string> Native owners of currently reachable VEVENT collections.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When complete native metadata cannot be resolved; never return a guessed empty set.
	 */
	public function possibleOwners(string $actor): array;
}
