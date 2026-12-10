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
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;
use OCA\Mcp\Modules\Deck\Dependencies\DependencyChange;
use OCA\Mcp\Modules\Deck\Failures\DeckConflictException;
use OCA\Mcp\Modules\Deck\Presentation\DeckDependencyMessages;

/**
 * The Deck gateway narrowed to the caller's board scope (SC-DK), the door the tools, Talk references, MailCard and
 * the meeting preparation all use. The scope is read first, so an unreadable scope is unavailability before anything
 * native runs; a call on a board outside, or on a list, card or label of it, gets the same refusal as a missing or
 * unreadable one before Deck runs it; lists and embedded references keep only boards inside. With no collection or item restriction,
 * the native call order is preserved after validating the mandatory policy. The reads live in {@see ScopedDeckReads}; this class adds
 * the writes, and a board created under a restricted scope is refused since it would never enter it.
 */
final class ScopedDeckGateway extends ScopedDeckReads implements DeckGatewayInterface {
	/** {@inheritDoc} */
	public function changeDependency(string $userId, int $originId, int $targetId, bool $assign, array $expected, ?CardProtectionSnapshot $protection = null): void {
		$protection ??= $this->scope->cards();
		$this->card($userId, $originId, $protection);
		$this->card($userId, $targetId, $protection);
		if (!$this->scope->needsFiltering($userId)) {
			$this->inner->changeDependency($userId, $originId, $targetId, $assign, $expected, $protection);
			return;
		}
		// The plan signed the scope-narrowed state: compare it the same way right before the effect, then hand the
		// native gateway its own fresh snapshot, so only a change inside the scope (or a native cycle) refuses.
		$native = $this->inner->dependencyChangeState($userId, $originId, $targetId, $assign, protection: $protection);
		if (DependencyChange::snapshot($this->cards->state($userId, $native, $protection)) !== $expected) {
			throw new DeckConflictException(DeckDependencyMessages::dependencyPlanChanged());
		}
		$this->inner->changeDependency($userId, $originId, $targetId, $assign, DependencyChange::snapshot($native), $protection);
	}

	/** {@inheritDoc} */
	public function unlinkCardFile(string $userId, int $cardId, int $attachmentId, array $expected, ?CardProtectionSnapshot $protection = null): void {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		$this->inner->unlinkCardFile($userId, $cardId, $attachmentId, $expected, $protection);
	}

	/** {@inheritDoc} */
	public function changeCardLabel(string $userId, int $cardId, int $labelId, bool $assign, array $requested, array $expected, ?CardProtectionSnapshot $protection = null): void {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		$this->inner->changeCardLabel($userId, $cardId, $labelId, $assign, $requested, $expected, $protection);
	}

	/** {@inheritDoc} */
	public function assignCardUser(string $userId, int $cardId, string $assignee, bool $deferDelivery = false, ?CardProtectionSnapshot $protection = null): Assignment {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		return $this->inner->assignCardUser($userId, $cardId, $assignee, $deferDelivery, $protection);
	}

	/** {@inheritDoc} */
	public function unassignCardUser(string $userId, int $cardId, string $assignee, ?CardProtectionSnapshot $protection = null): Assignment {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		return $this->inner->unassignCardUser($userId, $cardId, $assignee, $protection);
	}

	/** {@inheritDoc} */
	public function createCard(string $userId, int $stackId, string $title, string $description, ?string $duedate, ?int $order = null, ?CardProtectionSnapshot $protection = null): Card {
		$protection ??= $this->scope->cards();
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->createCard($userId, $stackId, $title, $description, $duedate, $order, $protection), $protection);
	}

	/** {@inheritDoc} */
	public function updateCard(string $userId, Card $card, string $title, string $description, ?string $duedate, ?CardProtectionSnapshot $protection = null): Card {
		$protection ??= $this->scope->cards();
		$this->card($userId, (int)$card->getId(), $protection);
		return $this->cards->card($userId, $this->inner->updateCard($userId, $card, $title, $description, $duedate, $protection), $protection);
	}

	/** {@inheritDoc} */
	public function moveCard(string $userId, int $cardId, int $stackId, ?int $order, ?CardProtectionSnapshot $protection = null): Card {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->moveCard($userId, $cardId, $stackId, $order, $protection), $protection);
	}

	/** {@inheritDoc} */
	public function cloneCard(string $userId, int $cardId, int $stackId, ?CardProtectionSnapshot $protection = null): Card {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		$this->stack($userId, $stackId);
		return $this->cards->card($userId, $this->inner->cloneCard($userId, $cardId, $stackId, $protection), $protection);
	}

	/** {@inheritDoc} */
	public function deleteCard(string $userId, int $cardId, ?CardProtectionSnapshot $protection = null): Card {
		$protection ??= $this->scope->cards();
		$this->card($userId, $cardId, $protection);
		return $this->inner->deleteCard($userId, $cardId, $protection);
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
	public function deleteEmptyStack(string $userId, int $stackId, ?CardProtectionSnapshot $protection = null): Stack {
		$protection ??= $this->scope->cards();
		$this->stack($userId, $stackId);
		return $this->inner->deleteEmptyStack($userId, $stackId, $protection);
	}

	/** {@inheritDoc} */
	public function deleteEmptyBoard(string $userId, int $boardId, ?CardProtectionSnapshot $protection = null): Board {
		$protection ??= $this->scope->cards();
		$this->scope->require($userId, $boardId);
		return $this->inner->deleteEmptyBoard($userId, $boardId, $protection);
	}

}
