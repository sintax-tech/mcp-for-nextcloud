<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Acl, Board, BoardMapper};
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\PermissionService;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Labels\{LabelInput, LabelPlans, LabelSnapshot};
use OCP\AppFramework\Db\DoesNotExistException;

/** Reads fresh scoped native catalogs and uses the existing single-label write boundaries. */
final class AlignmentBoards {
	/** @param DeckServiceContext $services Request-bound native services. @param BoardScope $scope Board policy.
	 * @param DeckLabelCatalog $labels Scoped label paths. */
	public function __construct(private DeckServiceContext $services, private BoardScope $scope, private DeckLabelCatalog $labels) {}

	/** @param string $actor Authenticated caller. @param int $id Requested board.
	 * @param bool $manage Whether the caller must manage this active board.
	 * @return array<string,mixed>|null Fresh catalog or the same refusal for missing and inaccessible boards. */
	public function read(string $actor, int $id, bool $manage): ?array {
		return $this->readBoards($actor, [$id => $manage])[$id] ?? null;
	}

	/** @param string $actor Authenticated caller. @param int $source Reference board. @param int $target Destination board.
	 * @return array{0:?array<string,mixed>,1:?array<string,mixed>} Reference and managed destination from one fresh inventory. */
	public function readPair(string $actor, int $source, int $target): array {
		$boards = $this->readBoards($actor, [$source => false, $target => true]);
		return [$boards[$source] ?? null, $boards[$target] ?? null];
	}

	/** @param string $actor Authenticated caller. @param array<int,bool> $requested Board IDs mapped to a MANAGE requirement.
	 * @return array<int,array<string,mixed>> Only available, authorized catalogs. */
	private function readBoards(string $actor, array $requested): array {
		$requested = array_filter($requested, fn (int $id): bool => $this->scope->allows($actor, $id), ARRAY_FILTER_USE_KEY);
		if ($requested === []) {
			return [];
		}
		$this->services->bindUser($actor);
		$mapper = $this->services->get(BoardMapper::class);
		// find() caches boards. The inventory refreshes the boards and their ACLs once per read.
		try {
			$inventory = $mapper->findAllForUser($actor, null, true);
		} catch (NoPermissionException|DoesNotExistException) {
			return [];
		}
		$result = [];
		foreach ($inventory as $board) {
			$id = (int)$board->getId();
			if (isset($requested[$id])) {
				$catalog = $this->readBoard($actor, $mapper, $board, $requested[$id]);
				if ($catalog !== null) {
					$result[$id] = $catalog;
				}
			}
		}
		return $result;
	}

	/** @param string $actor Authenticated caller. @param BoardMapper $mapper Native permission mapper.
	 * @param Board $board Fresh inventory entry. @param bool $manage Whether the caller must manage this active board.
	 * @return array<string,mixed>|null Authorized catalog. */
	private function readBoard(string $actor, BoardMapper $mapper, Board $board, bool $manage): ?array {
		if ((int)$board->getDeletedAt() !== 0 || $board->getExternalId() !== null || ($manage && $board->getArchived())) {
			return null;
		}
		$id = (int)$board->getId();
		try {
			if (!$this->services->get(PermissionService::class)->checkPermission($mapper, $id,
				$manage ? Acl::PERMISSION_MANAGE : Acl::PERMISSION_READ)) {
				return null;
			}
			$owner = (string)$board->getOwner();
			return ['boardId' => $id, 'board' => ['owner' => $owner, 'ownerDisplayName' => $this->services->displayName($owner),
				'name' => $board->getTitle()], 'labels' => $this->labels->readBoardLabels($actor, $id)];
		} catch (NoPermissionException|DoesNotExistException) {
			return null;
		}
	}

	/** @param string $actor Authenticated caller. @param array<string,mixed> $target Revalidated managed catalog.
	 * @param array<string,mixed> $item Approved exact new label or recoloring.
	 * @return array<string,mixed> Native returned label. */
	public function apply(string $actor, array $target, array $item): array {
		$id = $target['boardId'];
		$this->scope->require($actor, $id);
		if ($item['before'] === null) {
			return $this->labels->createLabel($actor, $id, LabelInput::title($item['title']), $item['color']);
		}
		$state = $target + ['label' => $item['before']];
		$after = LabelPlans::updated(['color' => $item['color']], $state);
		return $this->labels->updateLabel($actor, $item['before']['id'], $after['title'], $after['color'], LabelSnapshot::of($state, false));
	}
}
