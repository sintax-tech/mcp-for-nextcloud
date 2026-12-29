<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{CardMapper, StackMapper};
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;

/** A container restore must respect protected descendants, including those still in the trash. */
final class TrashProtection {
	/** @param DeckServiceContext $services Scoped request’s native services. */
	public function __construct(private DeckServiceContext $services) {}

	/** @param string $actor Authenticated caller. @param int $boardId Native board ID.
	 * @param int|null $stackId Restrict to this list when restoring a list.
	 * @param CardProtectionSnapshot $policy Current card exclusion facts.
	 * @return bool Whether the restored container can be shown and restored as a whole. */
	public function allows(string $actor, int $boardId, ?int $stackId, CardProtectionSnapshot $policy): bool {
		if (!$policy->hasRules($actor)) {
			return true;
		}
		$cards = $this->services->get(CardMapper::class);
		$stacks = $this->services->get(StackMapper::class);
		$ids = $stackId === null ? array_map(static fn ($stack): int => (int)$stack->getId(),
			[...$stacks->findAll($boardId), ...$stacks->findDeleted($boardId)]) : [$stackId];
		foreach ($ids as $id) {
			foreach ([$cards->findAllByStack($id), $cards->findAllArchived($id)] as $batch) {
				foreach ($batch as $card) {
					if (!CardProtectionRead::allows($actor, (int)$card->getId(), $policy)) {
						return false;
					}
				}
			}
		}
		foreach ($cards->findDeleted($boardId) as $card) {
			if (($stackId === null || (int)$card->getStackId() === $stackId)
				&& !CardProtectionRead::allows($actor, (int)$card->getId(), $policy)) {
				return false;
			}
		}
		return true;
	}
}
