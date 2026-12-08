<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Closed registry extension point: a missing family codec must fail the complete policy read. */
interface EventRuleCodec {
	/** @return string Unique code-registered family. */
	public function family(): string;

	/** @param array<string,mixed> $value Exact decoded identity object; reject missing/extra fields and invalid types.
	 * @return EventRuleIdentity Complete typed identity, retaining any occurrence RID.
	 * @throws \InvalidArgumentException For unsupported or malformed values, without native data in the error.
	 */
	public function decode(array $value): EventRuleIdentity;

	/** @param EventRuleIdentity $identity Complete typed value of this codec's exact family.
	 * @return array<string,mixed> Canonical identity object, with no native title/date/participant metadata.
	 * @throws \InvalidArgumentException For an identity outside this codec's family.
	 */
	public function encode(EventRuleIdentity $identity): array;
}
