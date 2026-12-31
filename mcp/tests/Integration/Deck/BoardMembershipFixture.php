<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Db\{Acl, AclMapper, AssignmentMapper, BoardMapper, CardMapper, StackMapper};
use OCA\Deck\Service\{AssignmentService, BoardService, PermissionService};
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\Server;

/** Reads native ACLs, assignments and notification delivery in an independent Deck request. */
final class BoardMembershipFixture {
	/** @param string $actor Disposable fixture account.
	 * @param string $action Seed one assignment or observe the result.
	 * @param array<string,mixed> $in Disposable board, card and recipient.
	 * @return array<string,mixed> Verified native state. */
	public static function run(string $actor, string $action, array $in): array {
		$board = (int)$in['boardId'];
		$card = (int)($in['cardId'] ?? 0);
		$uid = $in['recipient'];
		$permissions = Server::get(PermissionService::class);
		$boards = Server::get(BoardMapper::class);
		if (in_array($action, ['oauth-owned-members-share', 'oauth-owned-members-assign', 'oauth-owned-members-orphan', 'oauth-owned-members-orphan-stack'], true)) {
			if ($boards->find($board)->getOwner() !== $actor) {
				throw new \RuntimeException('Membership fixture requires its own board');
			}
			if ($action === 'oauth-owned-members-share') {
				return ['aclId' => Server::get(BoardService::class)->addAcl($board, Acl::PERMISSION_TYPE_USER, $uid, false, true, false)->getId()];
			}
			Server::get(AssignmentService::class)->assignUser($card, $uid);
			if ($action === 'oauth-owned-members-orphan-stack') {
				return self::removeStackWithArchivedCard($board, $card, $uid);
			}
			if ($action === 'oauth-owned-members-orphan') {
				$cards = Server::get(CardMapper::class);
				if ($cards->findBoardId($card) !== $board) {
					throw new \RuntimeException('The orphan fixture requires a card on its own board');
				}
				$cards->delete($cards->find($card, false));
			}
		}
		return [
			'ids' => array_map(static fn (Acl $acl): int => (int)$acl->getId(), Server::get(AclMapper::class)->findAll($board)),
			'assigned' => array_map(static fn ($assignment): string => $assignment->getParticipant(), Server::get(AssignmentMapper::class)->findAll($card)),
			'readable' => $permissions->getPermissions($board, $uid)[Acl::PERMISSION_READ],
			'notifications' => self::notifications($board, $uid),
		];
	}

	/** @param int $board Owned fixture board.
	 * @param int $id Fixture card.
	 * @param string $uid Assigned account.
	 * @return array{archived:bool,assigned:bool} Surviving native orphan facts. */
	private static function removeStackWithArchivedCard(int $board, int $id, string $uid): array {
		$cards = Server::get(CardMapper::class);
		$stacks = Server::get(StackMapper::class);
		$card = $cards->find($id, false);
		$stack = $stacks->find($card->getStackId());
		if ((int)$stack->getBoardId() !== $board) {
			throw new \RuntimeException('The orphan fixture requires a card on its own board');
		}
		$card->setArchived(true);
		$cards->update($card);
		$stacks->delete($stack);
		try {
			$stacks->find((int)$stack->getId());
		} catch (DoesNotExistException) {
			return [
				'archived' => (bool)$cards->find($id, false)->getArchived(),
				'assigned' => array_filter(Server::get(AssignmentMapper::class)->findAll($id),
					static fn ($assignment): bool => $assignment->getParticipant() === $uid) !== [],
			];
		}
		throw new \RuntimeException('The native mapper did not delete the fixture stack');
	}

	/** @param int $board Fixture board identity. @param string $uid Fixture recipient.
	 * @return int Native share notifications for this recipient and board. */
	private static function notifications(int $board, string $uid): int {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select($query->func()->count('*'))->from('notifications')
			->where($query->expr()->eq('app', $query->createNamedParameter('deck')))
			->andWhere($query->expr()->eq('user', $query->createNamedParameter($uid)))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter((string)$board)))
			->andWhere($query->expr()->eq('subject', $query->createNamedParameter('board-shared')));
		$result = $query->executeQuery();
		try {
			return (int)$result->fetchOne();
		} finally {
			$result->closeCursor();
		}
	}
}
