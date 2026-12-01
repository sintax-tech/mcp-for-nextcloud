<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use Closure;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;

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
		return $this->narrowCard($userId, $card, $this->scope->predicate($userId));
	}

	/**
	 * @param string $userId authenticated caller
	 * @param list<Card> $cards cards returned by Deck
	 * @return list<Card> each card narrowed by card()
	 */
	public function cards(string $userId, array $cards): array {
		$admit = $this->scope->predicate($userId);
		if ($admit === null) { return $cards; }
		return array_map(fn (Card $card): Card => $this->narrowCard($userId, $card, $admit), $cards);
	}

	/**
	 * @param string $userId authenticated caller
	 * @param list<Stack> $stacks stacks returned by Deck, with their cards embedded
	 * @return list<Stack> the same stacks, cloned where an embedded card changed
	 */
	public function stacks(string $userId, array $stacks): array {
		$admit = $this->scope->predicate($userId);
		if ($admit === null) {
			return $stacks;
		}
		return array_map(function (Stack $stack) use ($userId, $admit): Stack {
			$cards = $stack->getCards() ?? [];
			$narrowed = array_map(fn (Card $card): Card => $this->narrowCard($userId, $card, $admit), $cards);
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
		if ($graph === null || !$this->scope->needsFiltering($userId)) {
			return $graph;
		}
		$nodes = $this->scope->filter($userId, $graph['nodes'], static fn (array $node): int => (int)$node['boardId']);
		$inside = array_flip(array_map(static fn (array $node): int => (int)$node['card']->getId(), $nodes));
		$edges = array_values(array_filter($graph['edges'],
			static fn (array $edge): bool => isset($inside[(int)$edge['originId']], $inside[(int)$edge['targetId']])));
		// Only what the root reaches through cards inside stays: no path through a hidden card is suggested.
		$reached = isset($inside[(int)$graph['rootId']]) ? [(int)$graph['rootId'] => true] : [];
		for ($queue = array_keys($reached); $queue !== []; ) {
			$from = array_shift($queue);
			foreach ($edges as $edge) {
				if ((int)$edge['originId'] === $from && !isset($reached[(int)$edge['targetId']])) {
					$reached[(int)$edge['targetId']] = true;
					$queue[] = (int)$edge['targetId'];
				}
			}
		}
		$graph['nodes'] = array_values(array_filter($nodes, static fn (array $node): bool => isset($reached[(int)$node['card']->getId()])));
		$graph['edges'] = array_values(array_filter($edges, static fn (array $edge): bool => isset($reached[(int)$edge['originId']])));
		return $graph;
	}

	/**
	 * Narrows a dependency change state to the scope, the same way for the signed plan and right before the effect:
	 * the origin's relations and the preview graph keep only cards of boards inside. Origin and target were admitted.
	 *
	 * @param string $userId authenticated caller
	 * @param array<string, mixed> $state native readable state of DeckDependencyGateway
	 * @return array<string, mixed> the narrowed state; unchanged for an unrestricted caller
	 */
	public function state(string $userId, array $state): array {
		if (!$this->scope->needsFiltering($userId)) {
			return $state;
		}
		if (isset($state['origin']['targets'])) {
			$state['origin']['targets'] = $this->scope->filter($userId, $state['origin']['targets'], static fn (array $t): int => (int)$t['boardId']);
		}
		if (array_key_exists('graph', $state)) {
			$state['graph'] = $this->graph($userId, $state['graph']);
		}
		return $state;
	}
	/** @param string $userId Authenticated caller.
	 * @param Card|null $card Native card, cloned only when narrowing dependencies.
	 * @param Closure(int):bool|null $admit One validated batch snapshot, null when no filtering applies.
	 * @return Card|null Native card or narrowed clone, without rereading policy for embedded references.
	 */
	private function narrowCard(string $userId, ?Card $card, ?Closure $admit): ?Card {
		if ($card === null || $admit === null) { return $card; }
		return CardReferenceFilter::narrowDependencies($card, function (int $id) use ($userId, $admit): bool {
			$boardId = $this->parents->ofCard($userId, $id);
			return $boardId !== null && $admit($boardId);
		});
	}

}
