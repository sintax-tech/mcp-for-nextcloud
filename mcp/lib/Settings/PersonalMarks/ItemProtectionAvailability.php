<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use OCA\Mcp\Access\Excluding\CollectionExclusionActivation;
use OCA\Mcp\Access\Excluding\Cards\CardRuleActivation;
use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;
use OCA\Mcp\Access\Policy\ScopeInactive;

/** One code-defined joint gate for all item UI routes, checked after session admission and before any native/policy read. */
final class ItemProtectionAvailability {
	/**
	 * @param CollectionExclusionActivation $collections Collection consumer composition switch.
	 * @param CardRuleActivation $cards Card consumer composition switch.
	 * @param EventRuleActivation $events Event and occurrence consumer composition switch.
	 * @return void No value is returned.
	 */
	public function __construct(private CollectionExclusionActivation $collections = new CollectionExclusionActivation(),
		private CardRuleActivation $cards = new CardRuleActivation(), private EventRuleActivation $events = new EventRuleActivation()) {}

	/**
	 * @return void No native or policy access is performed here.
	 * @throws ScopeInactive With a content-free refusal unless all three production switches are open.
	 */
	public function assertOpen(): void {
		if (!$this->collections->isActive() || !$this->cards->isActive() || !$this->events->isActive()) {
			throw new ScopeInactive('Item protections unavailable');
		}
	}
}
