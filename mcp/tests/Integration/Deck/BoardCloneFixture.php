<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Db\{Acl, AclMapper, AssignmentMapper, BoardMapper, Card, CardMapper, LabelMapper, StackMapper};
use OCA\Deck\Service\{AssignmentService, BoardService};
use OCP\Server;

/** Independent native setup and projection of board duplication, from the disposable owner CLI session. */
final class BoardCloneFixture {
	/** @param string $actor Disposable fixture owner. @param bool $seed Whether to add the copy scenario.
	 * @param array<string,mixed> $in Fixture IDs and local recipients. @return array<string,mixed> Native clone projection. */
	public static function run(string $actor, bool $seed, array $in): array {
		$id = (int)$in['boardId'];
		$board = Server::get(BoardMapper::class)->find($id);
		if ($board->getOwner() !== $actor) {
			throw new \RuntimeException('Board copy fixture requires ownership');
		}
		$cards = Server::get(CardMapper::class);
		if ($seed) {
			$service = Server::get(BoardService::class);
			$service->addAcl($id, Acl::PERMISSION_TYPE_USER, $in['recipient'], true, false, false);
			$service->addAcl($id, Acl::PERMISSION_TYPE_GROUP, 'mcp-it-deck-members', false, false, false);
			$card = $cards->find((int)$in['cardId'], false);
			$card->setDuedate(new \DateTime('2030-01-02T03:04:05Z'));
			$cards->update($card);
			Server::get(AssignmentService::class)->assignUser((int)$card->getId(), $in['recipient']);
			$peer = $cards->find((int)$in['peerId'], false);
			$peer->setArchived(true);
			$cards->update($peer);
		}
		$acls = array_map(static fn (Acl $acl): array => [$acl->getType(), $acl->getParticipant(),
			$acl->getPermissionEdit(), $acl->getPermissionShare(), $acl->getPermissionManage()], Server::get(AclMapper::class)->findAll($id));
		sort($acls);
		$labels = self::labels(Server::get(LabelMapper::class)->findAll($id));
		$lists = [];
		foreach (Server::get(StackMapper::class)->findAll($id) as $stack) {
			$stackId = (int)$stack->getId();
			$rows = array_map(self::card(...), array_merge($cards->findAll($stackId), $cards->findAllArchived($stackId)));
			sort($rows);
			$lists[$stack->getOrder()] = [$stack->getTitle(), $rows];
		}
		ksort($lists, SORT_NUMERIC);
		return ['title' => $board->getTitle(), 'owner' => $board->getOwner(), 'color' => $board->getColor(),
			'archived' => $board->getArchived(), 'acls' => $acls, 'labels' => $labels, 'lists' => array_values($lists)];
	}

	/** @param Card $card Stored native card. @return array<string,mixed> Copied fields and native relationships. */
	private static function card(Card $card): array {
		$id = (int)$card->getId();
		$assignments = array_map(static fn ($entry): array => [$entry->getType(), $entry->getParticipant()],
			Server::get(AssignmentMapper::class)->findAll($id));
		sort($assignments);
		return ['title' => $card->getTitle(), 'description' => $card->getDescription(), 'owner' => $card->getOwner(),
			'order' => $card->getOrder(), 'archived' => $card->getArchived(), 'due' => $card->getDuedate()?->getTimestamp(),
			'labels' => self::labels(Server::get(LabelMapper::class)->findAssignedLabelsForCard($id)), 'assignments' => $assignments];
	}

	/** @param list<\OCA\Deck\Db\Label> $labels Native labels. @return list<array{string,string}> Titles and colors. */
	private static function labels(array $labels): array {
		$rows = array_map(static fn ($label): array => [$label->getTitle(), $label->getColor()], $labels);
		sort($rows);
		return $rows;
	}
}
