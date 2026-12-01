<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

use InvalidArgumentException;
use OCA\Mcp\Platform\Numbers\DecimalCounter;

/**
 * Positive canonical decimal ids that fit a signed BIGINT (Files folder ids, calendar ids), ordered numerically: the
 * rule every scope saved since 1.1 was written with, kept byte for byte.
 */
final class DecimalIdentity implements ScopeIdentity {
	/** {@inheritDoc} */
	public function accepts(string $id): bool {
		try {
			return DecimalCounter::validate($id, DecimalCounter::MAX) !== '0';
		} catch (InvalidArgumentException) {
			return false;
		}
	}

	/** {@inheritDoc} */
	public function compare(string $a, string $b): int {
		return DecimalCounter::compare($a, $b);
	}
}
