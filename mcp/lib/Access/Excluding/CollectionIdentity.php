<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;

/** Native collection IDs are positive and independent across their three resource kinds. */
final class CollectionIdentity {
	public const KINDS = ['deck.board', 'calendar.collection', 'calendar.subscription'];
	/**
	 * @param string $kind Native collection family, never a module name or user ID.
	 * @param string $resourceId Canonical positive native integer, with no sign or leading zero.
	 * @throws InvalidArgumentException When the family or integer is ambiguous or unsupported.
	 */
	public function __construct(public readonly string $kind, public readonly string $resourceId) {
		if (!in_array($kind, self::KINDS, true)
			|| preg_match('/^[1-9][0-9]*$/D', $resourceId) !== 1
			|| (string)(int)$resourceId !== $resourceId) {
			throw new InvalidArgumentException('Invalid collection identity');
		}
	}

	/** @return string Internal key that cannot alias a regular calendar and a subscription. */
	public function key(): string {
		return $this->kind . ':' . $this->resourceId;
	}
}
