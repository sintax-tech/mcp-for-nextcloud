<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Acl, Board, BoardMapper, Card, CardMapper, Stack, StackMapper};
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\{CardService, PermissionService, StackService};
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCP\AppFramework\Db\DoesNotExistException;

/** Admission and native effects for the Deck trash and archive. */
final class DeckTrash {
	/**
	 * @param DeckServiceContext $services Lazily bound Deck services.
	 * @param BoardScope $scope Board and card admission.
	 * @param DeckBoards $boards Native inventory of the caller's own boards.
	 * @param TrashProtection $protection Checks descendants of a deleted container.
	 * @param DeckUndo $undo Native board and list restoration.
	 */
	public function __construct(private DeckServiceContext $services, private BoardScope $scope,
		private DeckBoards $boards, private TrashProtection $protection, private DeckUndo $undo) {}

	/** @param string $actor Authenticated viewer. @param int $boardId Exact board ID.
	 * @return list<Card> Admitted archived cards of a live board. */
	public function archived(string $actor, int $boardId): array {
		$this->scope->require($actor, $boardId);
		$cards = $this->scope->cards();
		$this->services->bindUser($actor);
		$archived = [];
		foreach ($this->services->get(StackService::class)->findAllArchived($boardId) as $stack) {
			foreach ($stack->getCards() ?? [] as $card) {
				if ((int)$card->getDeletedAt() === 0 && !$cards->excludes($actor, (string)$card->getId())) {
					$archived[] = $card;
				}
			}
		}
		return $archived;
	}

	/** @param string $actor Authenticated viewer. @param int|null $boardId Board filter, or null for owned boards.
	 * @return list<Board|Card|Stack> Admitted trash entries. */
	public function deleted(string $actor, ?int $boardId): array {
		$cards = $this->scope->cards();
		if ($boardId === null) {
			$boards = $this->scope->filterNative($actor, fn (): array => $this->boards->ownedBoards($actor),
				static fn (Board $board): int => (int)$board->getId());
			return array_values(array_filter($boards, fn (Board $board): bool => (int)$board->getDeletedAt() > 0
				&& $this->protection->allows($actor, (int)$board->getId(), null, $cards)));
		}
		$this->scope->require($actor, $boardId);
		$this->services->bindUser($actor);
		$deletedCards = $this->services->get(CardService::class)->fetchDeleted($boardId);
		$deletedStacks = $this->services->get(StackService::class)->fetchDeleted($boardId);
		return [
			...array_values(array_filter($deletedCards, static fn (Card $card): bool => !$cards->excludes($actor, (string)$card->getId()))),
			...array_values(array_filter($deletedStacks, fn (Stack $stack): bool =>
				$this->protection->allows($actor, $boardId, (int)$stack->getId(), $cards))),
		];
	}

	/** @param string $actor Authenticated caller. @param string $type Native item kind. @param int $id Exact item ID.
	 * @return TrashTarget Current target after scope, ownership, permissions and protections. */
	public function target(string $actor, string $type, int $id): TrashTarget {
		$cards = $this->scope->cards();
		$admit = $this->scope->predicate($actor);
		if ($type === 'card' && $cards->excludes($actor, (string)$id)) {
			self::unavailable();
		}
		try {
			$this->services->bindUser($actor);
			$target = $type === 'board' ? $this->ownedTarget($actor, $id) : $this->childTarget($actor, $type, $id, $admit);
		} catch (DoesNotExistException|NoPermissionException) {
			self::unavailable();
		}
		$boardId = (int)$target->board->getId();
		if (($admit !== null && !$admit($boardId)) || (int)$target->item->getDeletedAt() <= 0
			|| ($type !== 'card' && !$this->protection->allows($actor, $boardId, $type === 'stack' ? $id : null, $cards))) {
			self::unavailable();
		}
		return $target;
	}

	/** @param string $actor Authenticated owner. @param int $id Exact board ID.
	 * @return TrashTarget Only the owner can discover their deleted board by ID. */
	private function ownedTarget(string $actor, int $id): TrashTarget {
		foreach ($this->boards->ownedBoards($actor) as $board) {
			if ((int)$board->getId() === $id) {
				return new TrashTarget($board, $board);
			}
		}
		self::unavailable();
	}

	/** @param string $actor Authenticated caller. @param string $type Child kind. @param int $id Child ID.
	 * @param \Closure(int):bool|null $admit Current board scope and exclusions.
	 * @return TrashTarget Child of a live board, checked using the permission its native restore uses. */
	private function childTarget(string $actor, string $type, int $id, ?\Closure $admit): TrashTarget {
		$stacks = $this->services->get(StackMapper::class);
		$item = $type === 'card' ? $this->services->get(CardMapper::class)->find($id, false) : $stacks->find($id);
		$parent = $item instanceof Card ? $stacks->findStackFromCardId($id) : null;
		$stack = $item instanceof Card ? $parent : $item;
		if ($stack === null || ($item instanceof Card && $parent->getId() !== $item->getStackId())) {
			self::unavailable();
		}
		$boardId = (int)$stack->getBoardId();
		if ($admit !== null && !$admit($boardId)) {
			self::unavailable();
		}
		$board = $this->services->get(BoardMapper::class)->find($boardId, allowDeleted: true);
		if ((int)$board->getDeletedAt() > 0) {
			if ((string)$board->getOwner() === $actor) {
				throw new ToolFailure(Translator::t('Restore the Deck board first.'));
			}
			self::unavailable();
		}
		if (!$this->services->get(PermissionService::class)->checkPermission(null, $boardId,
			$type === 'card' ? Acl::PERMISSION_EDIT : Acl::PERMISSION_MANAGE)) {
			self::unavailable();
		}
		return new TrashTarget($item, $board, $parent);
	}

	/** @param string $actor Authenticated caller. @param TrashTarget $target Authorized approved target.
	 * @return bool Whether Deck answered with the same item restored. */
	public function restore(string $actor, TrashTarget $target): bool {
		$item = $target->item;
		$id = (int)$item->getId();
		$restored = match (true) {
			$item instanceof Board => $this->undo->restoreBoard($actor, $id),
			$item instanceof Stack => $this->undo->restoreDeletedStack($actor, $item),
			default => $this->restoreCard($item, $id),
		};
		if ((int)$restored->getId() !== $id || (int)$restored->getDeletedAt() !== 0) {
			return false;
		}
		return $this->readRestored($actor, $target);
	}

	/** @param string $actor Authenticated caller. @param TrashTarget $target Identity before restoration.
	 * @return bool Fresh read-back avoids a cached entity claiming success after a native purge. */
	private function readRestored(string $actor, TrashTarget $target): bool {
		$item = $target->item;
		$id = (int)$item->getId();
		$boardId = (int)$target->board->getId();
		if ($item instanceof Card) {
			$card = $this->services->get(CardMapper::class)->find($id, false);
			return (int)$card->getDeletedAt() === 0 && (int)$card->getStackId() === (int)$item->getStackId();
		}
		$entries = $item instanceof Board ? $this->boards->ownedBoards($actor)
			: $this->services->get(StackMapper::class)->findAll($boardId);
		foreach ($entries as $entry) {
			if ((int)$entry->getId() === $id) {
				return (int)$entry->getDeletedAt() === 0;
			}
		}
		return false;
	}

	/** @param Card $card Native deleted card. @param int $id Card ID.
	 * @return Card Native update; labels, assignments, comments and color are left in place. */
	private function restoreCard(Card $card, int $id): Card {
		$service = $this->services->get(CardService::class);
		$fields = TrashTarget::cardFields($card);
		// Passing archived:true to Deck would refuse an already archived card. Null retains the stored value.
		// Deck 1.19.4 validates the completion date as an ISO string before storing it as a DateTime.
		return $service->update($id, $fields['title'], $fields['stackId'], $fields['type'], $fields['owner'],
			$fields['description'], $fields['order'], $fields['duedate'], 0, null,
			DeckCardChanges::completionValue($card), ...DeckCardChanges::fieldsAfterDone($service, $card));
	}

	/** @return never A uniform refusal for inaccessible, missing, purged and already restored items. */
	private static function unavailable(): never {
		throw new ToolFailure(Translator::t('This item is unavailable in the Deck trash. It may have been restored or permanently deleted.'));
	}
}
