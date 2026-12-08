<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Single complete Calendar policy load per operation, without a parallel store or cross-operation decision cache. */
final class EventRuleEnforcement {
	/** @param EventRuleConfig $config Existing presence-aware official config adapter with the complete closed registry. */
	public function __construct(private EventRuleConfig $config) {}

	/** @return EventRuleSnapshot Reuse this immutable value inside one operation; reread for every new preview/confirm/effect.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the whole current policy cannot be read and validated.
	 */
	public function snapshot(): EventRuleSnapshot { return EventRuleSnapshot::fromRaw($this->config->read()); }
}
