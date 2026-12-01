<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use OCA\Mcp\Access\Excluding\ItemProtectionReadProvider;

/** Occurrence provider for the common facade; projection/validation stays in the single Calendar snapshot reader. */
final class CalendarOccurrenceProtectionProvider implements ItemProtectionReadProvider {
	/** @param EventRuleReadSnapshot $snapshot Complete local Calendar projection on the common policy connection. */
	public function __construct(private EventRuleReadSnapshot $snapshot) {}

	/** {@inheritDoc} */
	public function family(): string { return 'occurrence'; }

	/** {@inheritDoc} */
	public function snapshot(string $actorId, array $targets, array $contexts = []): array {
		return $this->snapshot->snapshot($this->family(), $actorId, $targets, $contexts);
	}
}
