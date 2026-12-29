<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Acl, BoardMapper};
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
		if (!$this->scope->allows($actor, $id)) {
			return null;
		}
		$this->services->bindUser($actor);
		$boards = $this->services->get(BoardMapper::class);
		try {
			// find() caches boards for the request. The inventory refreshes the board and its ACLs.
			foreach ($boards->findAllForUser($actor, null, true) as $board) {
				if ((int)$board->getId() !== $id) {
					continue;
				}
				if ((int)$board->getDeletedAt() !== 0 || $board->getExternalId() !== null || ($manage && $board->getArchived())) {
					return null;
				}
				if (!$this->services->get(PermissionService::class)->checkPermission($boards, $id,
					$manage ? Acl::PERMISSION_MANAGE : Acl::PERMISSION_READ)) {
					return null;
				}
				$owner = (string)$board->getOwner();
				return ['boardId' => $id, 'board' => ['owner' => $owner, 'ownerDisplayName' => $this->services->displayName($owner),
					'name' => $board->getTitle()], 'labels' => $this->labels->readBoardLabels($actor, $id)];
			}
		} catch (NoPermissionException|DoesNotExistException) {
			return null;
		}
		return null;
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
