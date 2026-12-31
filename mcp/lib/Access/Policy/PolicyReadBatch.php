<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

/** Owns one reader's policy across the independent callbacks of one HTTP request. */
final class PolicyReadBatch {
	/** The snapshot is opened lazily by the first policy read. */
	public ?PolicyOperationContext $snapshot = null;

	/** @param string $actor Authenticated reader for this request. */
	public function __construct(public readonly string $actor) {}

	public function __destruct() {
		$this->snapshot?->close();
	}
}
