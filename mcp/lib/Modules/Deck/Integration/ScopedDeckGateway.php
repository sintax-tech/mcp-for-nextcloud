<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use OCA\Mcp\Modules\Deck\Dependencies\DependencyChange;
use OCA\Mcp\Modules\Deck\Failures\DeckConflictException;
use OCA\Mcp\Modules\Deck\Presentation\DeckDependencyMessages;

/**
 * The Deck gateway narrowed to the caller's board scope (SC-DK), the door the tools, Talk references, MailCard and
 * the meeting preparation all use. The scope is read first, so an unreadable scope is unavailability before anything
 * native runs; a call on a board outside, or on a list, card or label of it, gets the same refusal as a missing or
 * unreadable one before Deck runs it; lists and embedded references keep only boards inside. An unrestricted caller
 * runs exactly the 1.4 call, with no extra native lookup. The reads live in {@see ScopedDeckReads}; this class adds
 * the writes, and a board created under a restricted scope is refused since it would never enter it.
 */
final class ScopedDeckGateway extends ScopedDeckReads implements DeckGatewayInterface {
	/** {@inheritDoc} */
	public function changeDependency(string $userId, int $originId, int $targetId, bool $assign, array $expected): void {
		$this->card($userId, $originId);
		$this->card($userId, $targetId);
		if (!$this->scope->needsFiltering($userId)) {
			$this->inner->changeDependency($userId, $originId, $targetId, $assign, $expected);
			return;
		}
		// The plan signed the scope-narrowed state: compare it the same way right before the effect, then hand the
		// native gateway its own fresh snapshot, so only a change inside the scope (or a native cycle) refuses.
		$native = $this->inner->dependencyChangeState($userId, $originId, $targetId, $assign);
		if (DependencyChange::snapshot($this->cards->state($userId, $native)) !== $expected) {
			throw new DeckConflictException(DeckDependencyMessages::dependencyPlanChanged());
		}
		$this->inner->changeDependency($userId, $originId, $targetId, $assign, DependencyChange::snapshot($native));
	}

	/** {@inheritDoc} */
	public function unlinkCardFile(string $userId, int $cardId, int $attachmentId, array $expected): void {
		$this->card($userId, $cardId);
		$this->inner->unlinkCardFile($userId, $cardId, $attachmentId, $expected);
	}

	/** {@inheritDoc} */
	public function changeCardLabel(string $userId, int $cardId, int $labelId, bool $assign, array $requested, array $expected): void {
		$this->card($userId, $cardId);
		$this->inner->changeCardLabel($userId, $cardId, $labelId, $assign, $requested, $expected);
	}

	/** {@inheritDoc} */
	public function assignCardUser(string $userId, int $cardId, string $assignee, bool $deferDelivery = false): Assignment {
		$this->card($userId, $cardId);
		return $this->inner->assignCardUser($userId, $cardId, $assignee, $deferDelivery);
	}

	/** {@inheritDoc} */
	public function unassignCardUser(string $userId, int $cardId, string $assignee): Assignment {
		$this->card($userId, $cardId);
		return $this->inner->unassignCardUser($userId, $cardId, $assignee);
	}

	/** {@inheritDoc} */
	public function createCard(string $userId, int $stackId, string $title, string $description, ?string $duedate, ?int $order = null): Card {
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->createCard($userId, $stackId, $title, $description, $duedate, $order));
	}

	/** {@inheritDoc} */
	public function updateCard(string $userId, Card $card, string $title, string $description, ?string $duedate): Card {
		$this->card($userId, (int)$card->getId());
		return $this->cards->card($userId, $this->inner->updateCard($userId, $card, $title, $description, $duedate));
	}

	/** {@inheritDoc} */
	public function moveCard(string $userId, int $cardId, int $stackId, ?int $order): Card {
		$this->card($userId, $cardId);
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->moveCard($userId, $cardId, $stackId, $order));
	}

	/** {@inheritDoc} */
	public function deleteCard(string $userId, int $cardId): Card {
		$this->card($userId, $cardId);
		return $this->inner->deleteCard($userId, $cardId);
	}

	/** {@inheritDoc} */
	public function createBoard(string $userId, string $title, string $color): Board {
		$this->scope->assertMayCreateBoard($userId);
		return $this->inner->createBoard($userId, $title, $color);
	}

	/** {@inheritDoc} */
	public function createStack(string $userId, int $boardId, string $title, ?int $order): Stack {
		$this->scope->require($userId, $boardId);
		return $this->inner->createStack($userId, $boardId, $title, $order);
	}

	/** {@inheritDoc} */
	public function deleteEmptyStack(string $userId, int $stackId): Stack {
		$this->stack($userId, $stackId);
		return $this->inner->deleteEmptyStack($userId, $stackId);
	}

	/** {@inheritDoc} */
	public function deleteEmptyBoard(string $userId, int $boardId): Board {
		$this->scope->require($userId, $boardId);
		return $this->inner->deleteEmptyBoard($userId, $boardId);
	}

}
