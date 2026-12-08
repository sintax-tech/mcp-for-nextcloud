<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Acl;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\PermissionService;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Native parent boards for the board scope (SC-DK), with the same native order the gateway already uses: a stack or
 * a label resolves its board id and then requires the caller's READ on that board (as `deletedStack()` does, so a
 * deleted stack still resolves); a card requires READ on the card itself before its board id is read (as
 * `cardBoardId()` does). A missing entity is Deck's own "Permission denied", so existence never leaks.
 */
final class NativeParentBoards implements ParentBoards {
	/** @param DeckServiceContext $services Caller-bound native services of this request. */
	public function __construct(private DeckServiceContext $services) {}

	/** {@inheritDoc} */
	public function ofStack(string $userId, int $stackId): int {
		$this->services->bindUser($userId);
		/** @var StackMapper $stacks */
		$stacks = $this->services->get(StackMapper::class);
		return $this->readable($stacks->findBoardId($stackId));
	}

	/** {@inheritDoc} */
	public function ofLabel(string $userId, int $labelId): int {
		$this->services->bindUser($userId);
		/** @var LabelMapper $labels */
		$labels = $this->services->get(LabelMapper::class);
		return $this->readable($labels->findBoardId($labelId));
	}

	/** {@inheritDoc} */
	public function ofCard(string $userId, int $cardId): ?int {
		$this->services->bindUser($userId);
		/** @var CardMapper $cards */
		$cards = $this->services->get(CardMapper::class);
		try {
			$this->services->get(PermissionService::class)->checkPermission($cards, $cardId, Acl::PERMISSION_READ);
		} catch (NoPermissionException|DoesNotExistException) {
			return null;
		}
		$boardId = $cards->findBoardId($cardId);
		return $boardId === null ? null : (int)$boardId;
	}

	/**
	 * @param int|null $boardId board id read from a mapper, null for a missing entity
	 * @return int the board, after the caller's READ on it
	 * @throws NoPermissionException for a missing board or one the caller cannot read
	 */
	private function readable(?int $boardId): int {
		if ($boardId === null) {
			throw new NoPermissionException('Permission denied');
		}
		$this->services->get(PermissionService::class)->checkPermission(null, $boardId, Acl::PERMISSION_READ);
		return $boardId;
	}
}
