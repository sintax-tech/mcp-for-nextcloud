<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Db\{Acl, BoardMapper, CardMapper};
use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\Service\{AssignmentService, BoardService, CardService, CommentService, StackService};
use OCP\Server;

/** Native Deck operations used by the UI and independent observations of disposable fixture cards. */
final class TrashFixture {
	public static function run(string $uid, string $action, array $input): array {
		$boardId = (int)$input['boardId'];
		$owned = Server::get(BoardMapper::class)->findAllByOwner($uid);
		if (!in_array($boardId, array_map(static fn ($board): int => $board->getId(), $owned), true)) {
			throw new \RuntimeException('Trash fixture requires an owned board');
		}
		$boards = Server::get(BoardService::class);
		$stacks = Server::get(StackService::class);
		$cards = Server::get(CardService::class);
		$mapper = Server::get(CardMapper::class);
		$comments = Server::get(CommentService::class);
		$id = (int)($input['cardId'] ?? 0);
		$stack = (int)($input['stackId'] ?? 0);
		return match ($action) {
			'metadata' => self::metadata($id, $boardId, $uid),
			'observe' => ['card' => $mapper->find($id)->jsonSerialize(), 'comments' => $comments->list($id)->getData(),
				'assignees' => Server::get(\OCA\Deck\Db\AssignmentMapper::class)->findAll($id)],
			'archive' => ['archived' => $cards->archive($id)->getArchived()],
			'delete-card' => ['deleted' => $cards->delete($id)->getDeletedAt()],
			'delete-stack' => ['deleted' => $stacks->delete($stack)->getDeletedAt()],
			'delete-board' => ['deleted' => $boards->delete($boardId)->getDeletedAt()],
			'share' => ['acl' => $boards->addAcl($boardId, Acl::PERMISSION_TYPE_USER, $input['recipient'], true, true, true)->getId()],
			'expire-card' => self::expire($mapper, $id),
			'purge' => ['purged' => $mapper->delete($mapper->find($id))->getId()],
			default => throw new \RuntimeException('Unknown Deck trash fixture action'),
		};
	}

	private static function expire(CardMapper $mapper, int $id): array {
		$card = $mapper->find($id, false);
		if ((int)$card->getDeletedAt() === 0) {
			throw new \RuntimeException('Expected an already deleted fixture card');
		}
		$card->setDeletedAt(time() - 10 * 3600);
		return ['deleted' => $mapper->update($card)->getDeletedAt()];
	}

	private static function metadata(int $id, int $boardId, string $uid): array {
		$card = Server::get(CardMapper::class)->find($id, false);
		Server::get(CardService::class)->update($id, $card->getTitle(), $card->getStackId(), $card->getType(),
			$uid, 'Restorable description', $card->getOrder(), '2027-04-02T12:00:00+00:00',
			done: new OptionalNullableValue('2027-04-01T12:00:00+00:00'), startdate: '2027-03-30T12:00:00+00:00');
		Server::get(AssignmentService::class)->assignUser($id, $uid, 0);
		Server::get(CommentService::class)->create($id, 'Preserved comment');
		return self::run($uid, 'observe', ['boardId' => $boardId, 'cardId' => $id]);
	}
}
