<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Checking;

use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;

/**
 * The board label catalog narrowed to the caller's board scope (SC-DK): a board, the board of a label or of a stack,
 * and for an assignment both the card's and the label's boards must be inside before Deck runs the call, with the
 * same refusal as a missing or unreadable one. The scope is read first; an unrestricted caller runs the 1.4 call.
 */
final class ScopedLabelCatalog implements DeckLabelCatalog {
	/**
	 * @param DeckLabelCatalog $inner the native label catalog
	 * @param BoardScope $scope the caller's board scope
	 * @param ParentBoards $parents native board of a label, stack or card, after the caller's READ
	 */
	public function __construct(private DeckLabelCatalog $inner, private BoardScope $scope, private ParentBoards $parents) {}

	/** {@inheritDoc} */
	public function readBoardLabels(string $userId, int $boardId): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->readBoardLabels($userId, $boardId);
	}

	/** {@inheritDoc} */
	public function boardLabelState(string $userId, int $boardId): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->boardLabelState($userId, $boardId);
	}

	/** {@inheritDoc} */
	public function labelState(string $userId, int $labelId): array {
		$this->label($userId, $labelId);
		return $this->inner->labelState($userId, $labelId);
	}

	/** {@inheritDoc} */
	public function stackLabels(string $userId, int $stackId): array {
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->parents->ofStack($userId, $stackId));
		}
		return $this->inner->stackLabels($userId, $stackId);
	}

	/** {@inheritDoc} */
	public function createLabel(string $userId, int $boardId, string $title, string $color): array {
		$this->scope->require($userId, $boardId);
		return $this->inner->createLabel($userId, $boardId, $title, $color);
	}

	/** {@inheritDoc} */
	public function updateLabel(string $userId, int $labelId, string $title, string $color, array $expected): array {
		$this->label($userId, $labelId);
		return $this->inner->updateLabel($userId, $labelId, $title, $color, $expected);
	}

	/** {@inheritDoc} */
	public function deleteLabel(string $userId, int $labelId, array $expected): void {
		$this->label($userId, $labelId);
		$this->inner->deleteLabel($userId, $labelId, $expected);
	}

	/** {@inheritDoc} */
	public function assignCardLabel(string $userId, int $cardId, int $labelId): void {
		$this->scope->requireCard($userId, $cardId, $this->scope->cards());
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->parents->ofCard($userId, $cardId) ?? 0);
			$this->scope->require($userId, $this->parents->ofLabel($userId, $labelId));
		}
		$this->inner->assignCardLabel($userId, $cardId, $labelId);
	}

	/** The label's board must be inside the scope; the native lookup runs only for a restricted caller. */
	private function label(string $userId, int $labelId): void {
		if ($this->scope->needsFiltering($userId)) {
			$this->scope->require($userId, $this->parents->ofLabel($userId, $labelId));
		}
	}
}
