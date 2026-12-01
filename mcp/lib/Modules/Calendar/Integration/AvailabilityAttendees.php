<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

/** Canonical participant addresses for one native scheduling request. */
final class AvailabilityAttendees {
	/** @param list<string> $addresses requested addresses @return list<string> unique canonical addresses */
	public static function normalize(array $addresses): array {
		return array_values(array_unique(array_map(static fn (string $email): string => strtolower((string)preg_replace('/^mailto:/i', '', trim($email))), $addresses)));
	}
}
