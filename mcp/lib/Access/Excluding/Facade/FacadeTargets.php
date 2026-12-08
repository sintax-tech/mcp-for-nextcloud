<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Cards\CardNativeAdmission;
use OCA\Mcp\Access\Excluding\Events\{EventRuleNativeContext, EventRulePreparations, PersonalEventPointer};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Validates the complete target batch before official native admission outside the policy mutex. */
final class FacadeTargets {
	/**
	 * @param CardNativeAdmission $cards Official Deck READ port, independent of MCP filters.
	 * @param EventRulePreparations $events Closed Calendar preparation composition.
	 */
	public function __construct(private CardNativeAdmission $cards, private EventRulePreparations $events) {}

	/**
	 * @param string $actor Enabled exact session owner.
	 * @param list<PersonalMarkTarget> $targets Complete requested batch, never partially admitted.
	 * @return void
	 * @throws InvalidArgumentException Invalid bounds, duplicate keys, foreign identities or missing native selection.
	 */
	public function validate(string $actor, array $targets): void {
		if (!array_is_list($targets) || count($targets) > 50) {
			throw new InvalidArgumentException();
		}
		$keys = [];
		foreach ($targets as $target) {
			if (!$target instanceof PersonalMarkTarget || isset($keys[$target->key()])) {
				throw new InvalidArgumentException();
			}
			$keys[$target->key()] = true;
			if ($target->kind === PersonalMarkTarget::CARD) {
				continue;
			}
			$base = $target->event ?? $target->occurrence?->event;
			if ($base === null || $base->subjectId !== $actor || $target->selection === null) {
				throw new InvalidArgumentException();
			}
		}
	}

	/**
	 * @param string $actor Current session owner.
	 * @param list<PersonalMarkTarget> $targets Exact bounded batch.
	 * @return array<string,EventRuleNativeContext> Calendar facts keyed by exact target, never inferred from actor ownership.
	 * @throws InvalidArgumentException Uniform native denial or invalid target batch.
	 * @throws PolicyUnavailable Missing or incoherent native preparation; never defaults to unprotected.
	 */
	public function contexts(string $actor, array $targets): array {
		$this->validate($actor, $targets);
		$cards = [];
		foreach ($targets as $target) {
			if ($target->kind === PersonalMarkTarget::CARD) {
				$cards[] = $target->cardId;
			}
		}
		if ($cards !== []) {
			$this->cards->assertReadable($actor, $cards);
		}
		$contexts = [];
		foreach ($targets as $target) {
			if ($target->kind !== PersonalMarkTarget::CARD) {
				$context = $this->events->prepare($actor, $target->selection);
				if ($context->key() !== $target->key()) {
					throw new PolicyUnavailable('Item protection native context unavailable');
				}
				$contexts[$target->key()] = $context;
			}
		}
		return $contexts;
	}

	/**
	 * @param PersonalMarkTarget $target Already validated selection, whose pointer is saved only for the owner.
	 * @return PersonalEventPointer|null Exact selected calendar/object URI; no lookup or administrative disclosure.
	 */
	public function pointer(PersonalMarkTarget $target): ?PersonalEventPointer {
		$selection = $target->selection?->baseSelection();
		return $selection === null ? null : new PersonalEventPointer($selection->calendarUri, $selection->objectUri);
	}
}
