<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

use InvalidArgumentException;

/** Typed Mail collection identities. Only accounts are admitted until SC-MB wires exact mailbox selection. */
final class CompositeIdentity implements ScopeIdentity {
	/** Canonical prefix of a whole native Mail account. */
	private const ACCOUNT = 'account:';

	/** {@inheritDoc} */
	public function accepts(string $id): bool {
		return str_starts_with($id, self::ACCOUNT)
			&& (new DecimalIdentity())->accepts(substr($id, strlen(self::ACCOUNT)));
	}

	/** {@inheritDoc} */
	public function compare(string $a, string $b): int {
		if (!$this->accepts($a) || !$this->accepts($b)) {
			throw new InvalidArgumentException('Invalid Mail scope identity');
		}
		return (new DecimalIdentity())->compare(substr($a, strlen(self::ACCOUNT)), substr($b, strlen(self::ACCOUNT)));
	}

	/**
	 * @param string $id positive canonical native account id, without casts or normalization
	 * @return string canonical identity of that whole account
	 * @throws InvalidArgumentException for any noncanonical component
	 */
	public static function account(string $id): string {
		if (!(new DecimalIdentity())->accepts($id)) {
			throw new InvalidArgumentException('Invalid Mail account identity');
		}
		return self::ACCOUNT . $id;
	}
}
