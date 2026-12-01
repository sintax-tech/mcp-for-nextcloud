<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

/** Canonical participant addresses for one native scheduling request. */
final class AvailabilityAttendees {
	/** @param list<string> $addresses requested addresses @return list<string> unique canonical addresses */
	public static function normalize(array $addresses): array {
		return array_values(array_unique(array_map(self::address(...), $addresses)));
	}
	/** @param string $email address with optional mailto prefix @return string canonical address */
	public static function address(string $email): string {
		return strtolower((string)preg_replace('/^mailto:/i', '', trim($email)));
	}
}
