<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Immutable operation-owned policy; callers cannot manufacture a snapshot from an arbitrary identity array. */
final readonly class CollectionExclusionSnapshot {
	/** @param array<string,true> $identities Complete identity set validated by the store. */
	private function __construct(private array $identities) {}

	/** @param CollectionExclusions $store Required validated-store port, never caller-supplied policy data.
	 * @return self One fresh complete snapshot, shared only within the owning operation.
	 * @throws PolicyUnavailable When the store cannot read or validate the entire document.
	 */
	public static function fromStore(CollectionExclusions $store): self {
		return new self($store->snapshot());
	}

	/** @return array<string,true> Captured value copied by PHP; changing the returned array cannot alter this snapshot. */
	public function identities(): array { return $this->identities; }
}
