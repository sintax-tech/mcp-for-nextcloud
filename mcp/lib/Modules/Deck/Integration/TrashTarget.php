<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Board, Card, Stack};
use OCA\Mcp\Platform\Text\VisibleText;

/** Native restore candidate and the exact state the caller approves. */
final class TrashTarget {
	/** @param Board|Card|Stack $item Admitted trash item. @param Board $board Parent board. @param Stack|null $parent The card’s list. */
	public function __construct(public readonly Board|Card|Stack $item, public readonly Board $board,
		public readonly ?Stack $parent = null) {}

	/** @return bool Whether the parent board prevents the child's native restore. */
	public function onArchivedBoard(): bool {
		return !($this->item instanceof Board) && $this->board->getArchived();
	}

	/** @param Board|Card|Stack $item Authorized native item.
	 * @return array<string,mixed> Visible identity, container ID and native removal time. */
	public static function listing(Board|Card|Stack $item): array {
		$row = self::identity($item) + ['deletedAt' => (int)$item->getDeletedAt()];
		return $row + match (true) {
			$item instanceof Card => ['stack_id' => (int)$item->getStackId()],
			$item instanceof Stack => ['board_id' => (int)$item->getBoardId()],
			default => [],
		};
	}

	/** @param Card $card Native card read for this approval.
	 * @return array<string,mixed> Fields written by the native card update. */
	public static function cardFields(Card $card): array {
		return [
			'title' => $card->getTitle(), 'stackId' => $card->getStackId(), 'type' => $card->getType(),
			'owner' => (string)$card->getOwner(), 'description' => $card->getDescription() ?? '',
			'order' => $card->getOrder(), 'duedate' => $card->getDuedate()?->format(DATE_ATOM),
			'done' => $card->getDone()?->format(DATE_ATOM), 'startdate' => DeckCardChanges::startDate($card),
			'archived' => $card->getArchived(), 'last_modified' => $card->getLastModified(),
		];
	}

	/** @return array<string,mixed> Exact mutable fields, bound to the plan without exposing them. */
	public function state(): array {
		return [
			'item' => self::identity($this->item, false), 'deleted' => $this->item->getDeletedAt(),
			'board' => self::identity($this->board, false), 'owner' => (string)$this->board->getOwner(),
			'archived' => $this->board->getArchived(),
			'parent' => $this->parent === null ? null : [self::identity($this->parent, false), $this->parent->getDeletedAt()],
			'fields' => match (true) {
				$this->item instanceof Card => self::cardFields($this->item),
				$this->item instanceof Stack => ['order' => $this->item->getOrder()],
				default => [],
			},
		];
	}

	/** @param Board|Card|Stack $item Native item. @param bool $visible Mark third-party text for display.
	 * @return array{type:string,id:int,title:string} Item identity for a listing or plan. */
	public static function identity(Board|Card|Stack $item, bool $visible = true): array {
		return [
			'type' => match (true) {
				$item instanceof Card => 'card',
				$item instanceof Stack => 'stack',
				default => 'board',
			},
			'id' => (int)$item->getId(),
			'title' => $visible ? VisibleText::markControls((string)$item->getTitle()) : (string)$item->getTitle(),
		];
	}
}
