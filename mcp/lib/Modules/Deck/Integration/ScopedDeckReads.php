<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use Closure;
use OCA\Deck\Db\Board;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use OCP\Files\File;
use OCP\Share\IShare;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Checking\ScopedLabelCatalog;

/**
 * Read side of the Deck gateway narrowed to the caller's board scope (SC-DK); {@see ScopedDeckGateway} completes it with
 * the writes. The scope is read first, so an unreadable scope is unavailability before anything native runs; a read of
 * a board outside, or of a list, card or label of it, gets the same refusal as a missing or unreadable one before Deck
 * runs it; lists, followup cards, dependency targets and embedded references keep only boards inside. An unrestricted
 * caller runs exactly the 1.4 call, with no extra native lookup.
 */
abstract class ScopedDeckReads implements DeckGatewayReads, DependencyNodeSource {
	/** Native ceiling of boards one followup scan examines (DeckFollowup::MAX_BOARDS), applied to the scope. */
	private const MAX_BOARDS = 100;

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
		return $this->scope->filterNative($userId, fn (): array => $this->inner->listBoards($userId), static fn (Board $b): int => (int)$b->getId());
	}

	/** {@inheritDoc} */
	public function ownedBoards(string $userId): array {
		return $this->scope->filterNative($userId, fn (): array => $this->inner->ownedBoards($userId), static fn (Board $b): int => (int)$b->getId());
	}

	/** {@inheritDoc} */
	public function dependencyChangeState(string $userId, int $originId, int $targetId, bool $assign, bool $checkCycle = true): array {
		$this->card($userId, $originId);
		$this->card($userId, $targetId);
		return $this->cards->state($userId, $this->inner->dependencyChangeState($userId, $originId, $targetId, $assign, $checkCycle));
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
		$admit = $this->scope->predicate($userId);
		if ($boardId !== null) {
			if ($boardId < 1 || ($admit !== null && !$admit($boardId))) { throw new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden()); }
			$result = $this->inner->followupCards($userId, $status, $boardId, $assignee, $dueBefore, $limit);
		} elseif ($admit !== null) {
			$result = $this->scopedFollowup($userId, $status, $assignee, $dueBefore, $limit, $admit);
		} else {
			$result = $this->inner->followupCards($userId, $status, null, $assignee, $dueBefore, $limit);
		}
		if (isset($result['items'])) {
			$items = $admit === null ? $result['items'] : array_values(array_filter($result['items'], static fn (array $item): bool => $admit((int)$item['boardId'])));
			$result['items'] = array_map(fn (array $item): array => ['card' => $this->cards->narrowCard($userId, $item['card'], $admit)] + $item, $items);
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
		$restricted = $this->scope->needsFiltering($userId);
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

	/**
	 * The followup scan of a restricted caller: the native board order narrowed to the scope BEFORE the native ceiling
	 * of {@see self::MAX_BOARDS} boards and the limit, then each board scanned natively (manage permission included)
	 * with what is still missing plus one. Cards and boards outside never fill the answer or mark it truncated.
	 *
	 * @param Closure(int):bool $admit Validated batch predicate, reused for boards, cards and references.
	 * @return array{items: list<array{card: Card, boardId: int}>, truncated: bool}
	 */
	private function scopedFollowup(string $userId, string $status, ?string $assignee, ?string $dueBefore, int $limit, Closure $admit): array {
		$boards = array_values(array_filter($this->inner->listBoards($userId), static fn (Board $b): bool => $admit((int)$b->getId())));
		$truncated = count($boards) > self::MAX_BOARDS;
		$items = [];
		foreach (array_slice($boards, 0, self::MAX_BOARDS) as $board) {
			if (count($items) > $limit) {
				break;
			}
			$part = $this->inner->followupCards($userId, $status, (int)$board->getId(), $assignee, $dueBefore, $limit - count($items) + 1);
			array_push($items, ...($part['items'] ?? []));
		}
		if (count($items) > $limit) {
			$truncated = true;
			$items = array_slice($items, 0, $limit);
		}
		return ['items' => $items, 'truncated' => $truncated];
	}

	/** The card's board must be inside the scope; the native board lookup runs only for a restricted caller. */
	protected function card(string $userId, int $cardId): void {
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->inner->cardBoardId($userId, $cardId));
		}
	}

	/** The stack's board must be inside the scope; the native board lookup runs only for a restricted caller. */
	protected function stack(string $userId, int $stackId): void {
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->parents->ofStack($userId, $stackId));
		}
	}

}
