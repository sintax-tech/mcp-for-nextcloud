<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Acl, AclMapper, BoardMapper, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService, StackService};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;

/** The authorized management view of a live Deck board and its lists. */
final class ManagedBoard {
	/** @param DeckServiceContext $services Request-local native services.
	 * @param BoardScope $scope Board grant scope and collection exclusions. */
	public function __construct(private DeckServiceContext $services, private BoardScope $scope) {}

	/** @param string $actor Authenticated manager.
	 * @param int $id Exact board ID.
	 * @param bool $lists Include the current non-deleted lists.
	 * @return array<string,mixed> Fresh raw state to authorize and sign. */
	public function read(string $actor, int $id, bool $lists): array {
		$this->scope->require($actor, $id);
		$this->services->bindUser($actor);
		$boards = $this->services->get(BoardMapper::class);
		if (!$this->services->get(PermissionService::class)->checkPermission($boards, $id, Acl::PERMISSION_MANAGE)) {
			self::refuse();
		}
		// find() is cached by Deck across calls in one request. Find the candidate in the fresh native inventory.
		foreach ($boards->findAllForUser($actor, null, true) as $board) {
			if ((int)$board->getId() === $id && (int)$board->getDeletedAt() === 0) {
				$owner = (string)$board->getOwner();
				$acls = [];
				foreach ($this->services->get(AclMapper::class)->findAll($id) as $acl) {
					$acls[(int)$acl->getId()] = [$acl->getType(), $acl->getParticipant(),
						$acl->getPermissionEdit(), $acl->getPermissionShare(), $acl->getPermissionManage()];
				}
				ksort($acls, SORT_NUMERIC);
				return ['id' => $id, 'title' => (string)$board->getTitle(), 'color' => (string)$board->getColor(),
					'archived' => (bool)$board->getArchived(), 'owner' => $owner, 'owner_name' => $this->services->displayName($owner),
					'acls' => $acls, 'lists' => $lists ? $this->lists($id) : []];
			}
		}
		self::refuse();
	}

	/** @param int $boardId Admitted board.
	 * @return list<array{id:int,title:string,order:int,deleted_at:int}> Fresh native order. */
	private function lists(int $boardId): array {
		$lists = [];
		foreach ($this->services->get(StackMapper::class)->findAll($boardId) as $stack) {
			$deletedAt = (int)$stack->getDeletedAt();
			if ((int)$stack->getBoardId() === $boardId && $deletedAt === 0) {
				$lists[] = ['id' => (int)$stack->getId(), 'title' => (string)$stack->getTitle(), 'order' => (int)$stack->getOrder(),
					'deleted_at' => $deletedAt];
			}
		}
		usort($lists, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
		return $lists;
	}

	/** @param string $actor Authenticated manager bound before the native write.
	 * @param int $id Approved board ID. @param string $title Final title.
	 * @param string $color Final color. @param bool $archived Final archive state.
	 * @return void Native board update. */
	public function updateBoard(string $actor, int $id, string $title, string $color, bool $archived): void {
		$this->services->assertUser($actor);
		$this->services->get(BoardService::class)->update($id, $title, $color, $archived);
	}

	/** @param string $actor Authenticated manager. @param int $boardId Approved parent.
	 * @param array{id:int,title:string,order:int,deleted_at:int} $list Current list. @param string $title New title.
	 * @return void Native list update. */
	public function renameList(string $actor, int $boardId, array $list, string $title): void {
		$this->services->assertUser($actor);
		$this->services->get(StackService::class)->update($list['id'], $title, $boardId, $list['order'], $list['deleted_at']);
	}

	/** @param string $actor Authenticated manager. @param int $id Approved list. @param int $position Desired zero-based position.
	 * @return void Native reorder updates the whole order and the board's change tracking. */
	public function reorder(string $actor, int $id, int $position): void {
		$this->services->assertUser($actor);
		$this->services->get(StackService::class)->reorder($id, $position);
	}

	/** @return never A uniform refusal for missing and inaccessible resources. */
	public static function refuse(): never {
		throw new ToolFailure(DeckRefusalMessages::errorNotFoundOrForbidden());
	}
}
