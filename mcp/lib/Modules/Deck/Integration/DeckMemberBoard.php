<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Acl;
use OCA\Deck\NoPermissionException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\AclMapper;
use OCA\Deck\Service\PermissionService;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;

/** Reads board membership under the caller's native ACL and MCP scope. */
final class DeckMemberBoard {
	/** @return array<string,int> Native ACL types, resolved only when Deck is present. */
	public static function types(): array {
		return ['user' => Acl::PERMISSION_TYPE_USER, 'group' => Acl::PERMISSION_TYPE_GROUP,
			'team' => Acl::PERMISSION_TYPE_CIRCLE, 'federated_user' => Acl::PERMISSION_TYPE_REMOTE];
	}

	/** @param DeckServiceContext $services Native request and actor.
	 * @param DeckObjectScope $scope MCP board admission. */
	public function __construct(private DeckServiceContext $services, private DeckObjectScope $scope) {}

	/** @return never Uniform refusal for an unavailable board, membership or effect. */
	public static function refuse(): never {
		throw new \OCA\Mcp\Mcp\Tools\Results\ToolFailure(DeckRefusalMessages::errorNotFoundOrForbidden());
	}

	/** @param string $actor Caller UID.
	 * @param int $id Board ID.
	 * @param string $operation Read, share or remove.
	 * @return array<string,mixed> Authorized board, entries and the actor's delegation rights. */
	public function read(string $actor, int $id, string $operation = 'read'): array {
		$this->services->bindUser($actor);
		if (!$this->scope->allows($actor, 'board', (string)$id)) {
			self::refuse();
		}
		/** @var PermissionService $permissions */
		$permissions = $this->services->get(PermissionService::class);
		/** @var BoardMapper $boards */
		$boards = $this->services->get(BoardMapper::class);
		$required = match ($operation) {
			'read' => Acl::PERMISSION_READ,
			'remove' => Acl::PERMISSION_MANAGE,
			default => Acl::PERMISSION_SHARE,
		};
		try {
			if (!$permissions->checkPermission($boards, $id, $required)) {
				self::refuse();
			}
			$board = $boards->find($id);
		} catch (NoPermissionException|DoesNotExistException) {
			self::refuse();
		}
		$acls = $this->services->get(AclMapper::class)->findAll($id);
		if ((int)$board->getDeletedAt() !== 0) {
			self::refuse();
		}
		$owner = (string)$board->getOwner();
		$entries = [];
		foreach ($acls as $acl) {
			$type = array_search($acl->getType(), self::types(), true);
			$entries[(int)$acl->getId()] = ['acl_id' => (int)$acl->getId(), 'type' => $type ?: 'other',
				'participant_id' => $acl->getParticipant(), 'permissions' => [
					'edit' => $acl->getPermissionEdit(), 'share' => $acl->getPermissionShare(),
					'manage' => $acl->getPermissionManage(),
				]];
		}
		ksort($entries, SORT_NUMERIC);
		$delegation = [];
		foreach (['edit' => Acl::PERMISSION_EDIT, 'share' => Acl::PERMISSION_SHARE, 'manage' => Acl::PERMISSION_MANAGE] as $name => $permission) {
			$delegation[$name] = $actor === $owner || $permissions->userCan($acls, $permission, $actor);
		}
		return ['board_id' => $id, 'title' => $board->getTitle(), 'owner' => $owner,
			'owner_name' => $this->services->displayName($owner), 'members' => array_values($entries),
			'delegation' => $delegation];
	}

	/** @param string $actor Caller UID.
	 * @param int $id Previously admitted board.
	 * @param int $limit Page size.
	 * @param int $offset Starting position.
	 * @return array{total:int,items:list<array{id:string,display_name:string}>} Native eligible assignee page. */
	public function assignees(string $actor, int $id, int $limit, int $offset): array {
		$this->services->assertUser($actor);
		/** @var PermissionService $permissions */
		$permissions = $this->services->get(PermissionService::class);
		$users = $permissions->findUsers($id, true);
		ksort($users, SORT_STRING);
		$result = [];
		foreach (array_slice($users, $offset, $limit, true) as $uid => $user) {
			$result[] = ['id' => (string)$uid, 'display_name' => ($user->getObjectSerialization()['displayname'] ?? '') ?: (string)$uid];
		}
		return ['total' => count($users), 'items' => $result];
	}
}
