<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Db\{Acl, AclMapper, AssignmentMapper, BoardMapper, StackMapper};
use OCA\Deck\Service\{AssignmentService, BoardService, StackService};
use OCP\Server;

/** Independent native setup and observation of an OAuth fixture's owned board. */
final class BoardEditFixture {
	/** @param string $uid Disposable owner. @param string $action Setup or observe.
	 * @param array<string,mixed> $args Owned fixture identities.
	 * @return array<string,mixed> Native order, ACLs and card participants. */
	public static function run(string $uid, string $action, array $args): array {
		$id = (int)$args['boardId'];
		$boards = Server::get(BoardMapper::class);
		$board = $boards->find($id);
		if ((string)$board->getOwner() !== $uid) {
			throw new \RuntimeException('Board edits require an owned fixture');
		}
		if ($action === 'seed') {
			$stacks = Server::get(StackService::class);
			$stacks->create('Review', $id, 2);
			$stacks->create('Done', $id, 3);
			Server::get(AssignmentService::class)->assignUser((int)$args['cardId'], $uid);
			Server::get(BoardService::class)->addAcl($id, Acl::PERMISSION_TYPE_USER, $args['recipient'], false, false, false);
		} elseif ($action === 'share') {
			Server::get(BoardService::class)->addAcl($id, Acl::PERMISSION_TYPE_USER, $args['recipient'], false, false, false);
		}
		$stacks = [];
		foreach (Server::get(StackMapper::class)->findAll($id) as $stack) {
			$stacks[$stack->getOrder()] = $stack->getId();
		}
		ksort($stacks, SORT_NUMERIC);
		return ['order' => array_values($stacks), 'acls' => Server::get(AclMapper::class)->findAll($id),
			'assignees' => Server::get(AssignmentMapper::class)->findAll((int)$args['cardId'])];
	}
}
