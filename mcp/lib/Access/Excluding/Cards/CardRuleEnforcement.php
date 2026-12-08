<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

/** Runtime participant of the same card store, with no retained snapshot between preview and effect. */
final class CardRuleEnforcement implements CardProtections {
	/** @param CardRuleConfig $config Same official document used by mutations and administrative projections. */
	public function __construct(private CardRuleConfig $config) {}

	/** {@inheritDoc} */
	public function snapshot(): CardProtectionSnapshot { return CardProtectionSnapshot::fromConfig($this->config); }
}
