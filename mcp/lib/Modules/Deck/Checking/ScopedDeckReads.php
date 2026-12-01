<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Deck\Db\Board;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayReads;
use OCA\Mcp\Modules\Deck\Integration\DependencyNodeSource;
use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use OCP\Files\File;
use OCP\Share\IShare;

/**
 * Read side of the Deck gateway narrowed to the caller's board scope (SC-DK); {@see ScopedDeckGateway} completes it with
 * the writes. The scope is read first, so an unreadable scope is unavailability before anything native runs; a read of
 * a board outside, or of a list, card or label of it, gets the same refusal as a missing or unreadable one before Deck
 * runs it; lists, followup cards, dependency targets and embedded references keep only boards inside. An unrestricted
 * caller runs exactly the 1.4 call, with no extra native lookup.
 */
abstract class ScopedDeckReads implements DeckGatewayReads, DependencyNodeSource {
	/** Narrows cards, stacks and graphs Deck returns. */
	protected ScopedCards $cards;

	/**
	 * @param DeckGatewayInterface $inner the native gateway
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a stack, label or referenced card, after the caller's READ
	 */
	public function __construct(protected DeckGatewayInterface $inner, protected BoardScope $scope, protected ParentBoards $parents) {
		$this->cards = new ScopedCards($scope, $parents);
	}

	/** {@inheritDoc} */
	public function listBoards(string $userId): array {
		$this->scope->restricted($userId);
		return $this->scope->filter($userId, $this->inner->listBoards($userId), static fn (Board $b): int => (int)$b->getId());
	}

	/** {@inheritDoc} */
	public function ownedBoards(string $userId): array {
		$this->scope->restricted($userId);
		return $this->scope->filter($userId, $this->inner->ownedBoards($userId), static fn (Board $b): int => (int)$b->getId());
	}

	/** {@inheritDoc} */
	public function dependencyChangeState(string $userId, int $originId, int $targetId, bool $assign, bool $checkCycle = true): array {
		$this->card($userId, $originId);
		$this->card($userId, $targetId);
		$state = $this->inner->dependencyChangeState($userId, $originId, $targetId, $assign, $checkCycle);
		if (array_key_exists('graph', $state)) {
			$state['graph'] = $this->cards->graph($userId, $state['graph']);
		}
		return $state;
	}

	/** {@inheritDoc} */
	public function cardFileContext(string $userId, int $cardId, bool $edit): array {
		$this->card($userId, $cardId);
		return $this->inner->cardFileContext($userId, $cardId, $edit);
	}

	/** {@inheritDoc} */
	public function cardFileShares(string $userId, int $cardId): array {
		$this->card($userId, $cardId);
		return $this->inner->cardFileShares($userId, $cardId);
	}

	/** {@inheritDoc} */
	public function cardFileShare(string $userId, int $cardId, int $attachmentId): ?IShare {
		$this->card($userId, $cardId);
		return $this->inner->cardFileShare($userId, $cardId, $attachmentId);
	}

	/** {@inheritDoc} */
	public function cardFileShareExists(string $userId, int $cardId, int $attachmentId, File $node): bool {
		$this->card($userId, $cardId);
		return $this->inner->cardFileShareExists($userId, $cardId, $attachmentId, $node);
	}

	/** {@inheritDoc} */
	public function cardLabelState(string $userId, int $cardId, array $requested): array {
		$this->card($userId, $cardId);
		return $this->inner->cardLabelState($userId, $cardId, $requested);
	}

	/** {@inheritDoc} */
	public function listLabels(string $userId, int $boardId, int $limit, int $offset): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->listLabels($userId, $boardId, $limit, $offset);
	}

	/** {@inheritDoc} */
	public function boardLabels(): DeckLabelCatalog {
		return new ScopedLabelCatalog($this->inner->boardLabels(), $this->scope, $this->parents);
	}

	/** {@inheritDoc} */
	public function listStacks(string $userId, int $boardId): array {
		$this->scope->require($userId, $boardId);
		return $this->cards->stacks($userId, $this->inner->listStacks($userId, $boardId));
	}

	/** {@inheritDoc} */
	public function listCards(string $userId, int $stackId, int $limit, int $offset): array {
		$this->stack($userId, $stackId);
		$result = $this->inner->listCards($userId, $stackId, $limit, $offset);
		if (isset($result['items'])) {
			$result['items'] = $this->cards->cards($userId, $result['items']);
		}
		return $result;
	}

	/** {@inheritDoc} */
	public function followupCards(string $userId, string $status, ?int $boardId, ?string $assignee, ?string $dueBefore, int $limit): array {
		$boardId === null ? $this->scope->restricted($userId) : $this->scope->require($userId, $boardId);
		$result = $this->inner->followupCards($userId, $status, $boardId, $assignee, $dueBefore, $limit);
		if (isset($result['items'])) {
			$items = $this->scope->filter($userId, $result['items'], static fn (array $item): int => (int)$item['boardId']);
			$result['items'] = array_map(fn (array $item): array => ['card' => $this->cards->card($userId, $item['card'])] + $item, $items);
		}
		return $result;
	}

	/** {@inheritDoc} */
	public function findCard(string $userId, int $cardId): Card {
		$this->card($userId, $cardId);
		return $this->cards->card($userId, $this->inner->findCard($userId, $cardId));
	}

	/** {@inheritDoc} */
	public function validateAssignees(string $userId, int $stackId, array $assignees): array {
		$this->stack($userId, $stackId);
		return $this->inner->validateAssignees($userId, $stackId, $assignees);
	}

	/** {@inheritDoc} */
	public function stackOwnership(string $userId, int $stackId): array {
		$this->stack($userId, $stackId);
		return $this->inner->stackOwnership($userId, $stackId);
	}

	/** {@inheritDoc} */
	public function cardOwnership(string $userId, int $cardId): array {
		$this->card($userId, $cardId);
		return $this->inner->cardOwnership($userId, $cardId);
	}

	/** {@inheritDoc} */
	public function cardBoardId(string $userId, int $cardId): int {
		// The scope is read first: an unreadable scope never reaches the native lookup.
		$restricted = $this->scope->restricted($userId);
		$boardId = $this->inner->cardBoardId($userId, $cardId);
		if ($restricted) {
			$this->scope->require($userId, $boardId);
		}
		return $boardId;
	}

	/** {@inheritDoc} */
	public function boardOwnership(string $userId, int $boardId): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->boardOwnership($userId, $boardId);
	}

	/** {@inheritDoc} */
	public function stackCardCount(string $userId, int $stackId): int {
		$this->stack($userId, $stackId);
		return $this->inner->stackCardCount($userId, $stackId);
	}

	/** {@inheritDoc} */
	public function boardCardCount(string $userId, int $boardId): int {
		$this->scope->require($userId, $boardId);
		return $this->inner->boardCardCount($userId, $boardId);
	}

	/** {@inheritDoc} */
	public function cardState(string $userId, int $cardId): Card {
		$this->card($userId, $cardId);
		return $this->cards->card($userId, $this->inner->cardState($userId, $cardId));
	}

	/** {@inheritDoc} */
	public function findCreatedCard(string $userId, int $stackId, string $title, array $excludeIds = []): ?Card {
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->findCreatedCard($userId, $stackId, $title, $excludeIds));
	}

	/** {@inheritDoc} */
	public function cardAssignments(string $userId, int $cardId): array {
		$this->card($userId, $cardId);
		return $this->inner->cardAssignments($userId, $cardId);
	}

	/** {@inheritDoc} */
	public function stacksOf(string $userId, int $boardId): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->stacksOf($userId, $boardId);
	}

	/** {@inheritDoc} */
	public function deletedStack(string $userId, int $stackId): ?Stack {
		$this->stack($userId, $stackId);
		return $this->inner->deletedStack($userId, $stackId);
	}

	/** {@inheritDoc} */
	public function dependencyNode(string $userId, int $cardId, ?array &$view = null): array {
		$this->card($userId, $cardId);
		$node = $this->inner->dependencyNode($userId, $cardId, $view);
		if (isset($node['targets'])) {
			$node['targets'] = $this->scope->filter($userId, $node['targets'], static fn (array $t): int => (int)$t['boardId']);
		}
		return $node;
	}

	/** The card's board must be inside the scope; the native board lookup runs only for a restricted caller. */
	protected function card(string $userId, int $cardId): void {
		if ($this->scope->restricted($userId)) {
			$this->scope->require($userId, $this->inner->cardBoardId($userId, $cardId));
		}
	}

	/** The stack's board must be inside the scope; the native board lookup runs only for a restricted caller. */
	protected function stack(string $userId, int $stackId): void {
		if ($this->scope->restricted($userId)) {
			$this->scope->require($userId, $this->parents->ofStack($userId, $stackId));
		}
	}

}
