<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Lossless typed identity shared by series rules and the separate occurrence extension. */
interface EventRuleIdentity {
	/** @return string Exact registered family, never inferred from payload contents. */
	public function family(): string;

	/** @return string Type-separated digest of the complete identity, including RID for occurrences. */
	public function key(): string;

	/** @return EventExclusionIdentity Policy layer, actor/owner and UID shared by the two granularities. */
	public function baseIdentity(): EventExclusionIdentity;
}
