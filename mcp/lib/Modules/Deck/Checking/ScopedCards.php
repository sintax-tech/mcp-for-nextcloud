<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;

/**
 * Narrows what Deck returns to the board scope (SC-DK) after a call already admitted by its own board: the native
 * dependencies embedded in a card, the cards embedded in a stack and the nodes of a dependency graph keep only cards
 * of boards inside the scope, with no count of the others. A returned native entity is cloned before it changes, so
 * a cached Deck entity is never altered. Nothing runs for an unrestricted caller.
 */
final class ScopedCards {
	/**
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a referenced card, after the caller's READ
	 */
	public function __construct(private BoardScope $scope, private ParentBoards $parents) {}

	/**
	 * @param string $userId authenticated caller
	 * @param Card|null $card card returned by Deck
	 * @return Card|null the same card, or a clone whose dependencies keep only cards of boards inside the scope
	 */
	public function card(string $userId, ?Card $card): ?Card {
		if ($card === null || !method_exists($card, 'getDependentCards') || !$this->scope->restricted($userId)) {
			return $card;
		}
		$ids = $card->getDependentCards() ?? [];
		if ($ids === []) {
			return $card;
		}
		$kept = array_values(array_filter($ids, function (mixed $id) use ($userId): bool {
			$boardId = $this->parents->ofCard($userId, (int)$id);
			return $boardId !== null && $this->scope->allows($userId, $boardId);
		}));
		if ($kept === array_values($ids)) {
			return $card;
		}
		$card = clone $card;
		$card->setDependentCards($kept);
		return $card;
	}

	/**
	 * @param string $userId authenticated caller
	 * @param list<Card> $cards cards returned by Deck
	 * @return list<Card> each card narrowed by card()
	 */
	public function cards(string $userId, array $cards): array {
		return array_map(fn (Card $card): Card => $this->card($userId, $card), $cards);
	}

	/**
	 * @param string $userId authenticated caller
	 * @param list<Stack> $stacks stacks returned by Deck, with their cards embedded
	 * @return list<Stack> the same stacks, cloned where an embedded card changed
	 */
	public function stacks(string $userId, array $stacks): array {
		if (!$this->scope->restricted($userId)) {
			return $stacks;
		}
		return array_map(function (Stack $stack) use ($userId): Stack {
			$cards = $stack->getCards() ?? [];
			$narrowed = array_map(fn (Card $card): Card => $this->card($userId, $card), $cards);
			if ($narrowed === $cards) {
				return $stack;
			}
			$stack = clone $stack;
			$stack->setCards($narrowed);
			return $stack;
		}, $stacks);
	}

	/**
	 * Keeps the graph nodes of boards inside the scope and the edges between kept nodes. The cycle check of Deck's
	 * readable graph already ran and is not repeated: a refusal may come from cards outside, never naming them.
	 *
	 * @param string $userId authenticated caller
	 * @param array{nodes: list<array{card: Card, boardId: int}>, edges: list<array{originId: int, targetId: int}>}|null $graph
	 * @return array|null the narrowed graph, or null when there was none
	 */
	public function graph(string $userId, ?array $graph): ?array {
		if ($graph === null || !$this->scope->restricted($userId)) {
			return $graph;
		}
		$graph['nodes'] = $this->scope->filter($userId, $graph['nodes'], static fn (array $node): int => (int)$node['boardId']);
		$kept = array_flip(array_map(static fn (array $node): int => (int)$node['card']->getId(), $graph['nodes']));
		$graph['edges'] = array_values(array_filter($graph['edges'],
			static fn (array $edge): bool => isset($kept[(int)$edge['originId']], $kept[(int)$edge['targetId']])));
		return $graph;
	}
}
