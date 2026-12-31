<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Service\{BoardService, CardService, StackService};
use OCA\Deck\Sharing\DeckShareProvider;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Share\{IManager, IShare};

/** Native setup/cleanup and independent raw persistence in one fresh process, restricted to disposable OAuth owners. */
final class OAuthOwnedDeckFixture {
	/** Static fixture dispatcher. */
	private function __construct() {
	}

	/** @param string $uid Disposable owner already bound by actor.php. @param string $action Exact native action. @param array<string,mixed> $in Owned fixture IDs. @return array<string,mixed> Native resources or observations; never calls MCP. */
	public static function run(string $uid, string $action, array $in): array {
		if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) {
			throw new \RuntimeException('Owned Deck fixture requires a disposable OAuth user');
		}
		$boards = Server::get(BoardService::class);
		if ($action === 'oauth-owned-seed') {
			$board = $boards->create('Q3 native ' . bin2hex(random_bytes(5)), $uid, '112233');
			$stack = Server::get(StackService::class)->create('Q3 inbox', $board->getId(), 0);
			$target = Server::get(StackService::class)->create('Q3 target', $board->getId(), 1);
			$cards = Server::get(CardService::class);
			$a = $cards->create('Q3 source', $stack->getId(), 'plain', 0, $uid, 'Original description');
			$b = $cards->create('Q3 peer', $stack->getId(), 'plain', 1, $uid);
			$keep = $cards->create('Q3 preserved card', $target->getId(), 'plain', 0, $uid);
			$labels = Server::get(\OCA\Deck\Service\LabelService::class);
			$keepLabel = $labels->create('Q3 preserved label', '123456', $board->getId());
			$cards->assignLabel($a->getId(), $keepLabel->getId());
			$cards->assignLabel($b->getId(), $keepLabel->getId());
			$cards->assignDependentCard($a->getId(), $keep->getId());
			$empty = $boards->create('Q3 empty ' . bin2hex(random_bytes(5)), $uid, '445566');
			$file = Server::get(IRootFolder::class)->getUserFolder($uid)->newFile('q3-deck-' . $uid . '.txt', 'Q3 native file bytes');
			if (isset($in['shareWith'])) {
				$shares = Server::get(IManager::class);
				$shares->createShare($shares->newShare()->setNode($file)->setShareType(IShare::TYPE_USER)
					->setSharedBy($uid)->setSharedWith($in['shareWith'])->setPermissions(\OCP\Constants::PERMISSION_READ));
			}
			return ['boardId' => $board->getId(), 'stackId' => $stack->getId(), 'targetStackId' => $target->getId(),
				'cardId' => $a->getId(), 'peerId' => $b->getId(), 'keepId' => $keep->getId(), 'emptyBoardId' => $empty->getId(),
				'fileId' => (int)$file->getId(), 'fileName' => $file->getName(), 'keepLabelId' => $keepLabel->getId()];
		}
		if ($action === 'oauth-owned-alignment-reference') {
			$board = $boards->create('Q3 label reference', $uid, '112233');
			$labels = Server::get(\OCA\Deck\Service\LabelService::class);
			$labels->create('Q3 preserved label', '654321', $board->getId());
			$labels->create('Q3 new label', 'aabbcc', $board->getId());
			return ['boardId' => $board->getId()];
		}
		if ($action === 'oauth-owned-alignment-inspect') {
			return BoardLabelFixture::run($uid, 'board-label-inspect', $in);
		}
		if (str_starts_with($action, 'oauth-owned-members-')) {
			return BoardMembershipFixture::run($uid, $action, $in);
		}
		if (str_starts_with($action, 'oauth-owned-board-clone-')) {
			return BoardCloneFixture::run($uid, $action === 'oauth-owned-board-clone-seed', $in);
		}
		if (str_starts_with($action, 'oauth-owned-board-edit-')) {
			return BoardEditFixture::run($uid, substr($action, strlen('oauth-owned-board-edit-')), $in);
		}
		if (str_starts_with($action, 'oauth-owned-trash-')) {
			return TrashFixture::run($uid, substr($action, strlen('oauth-owned-trash-')), $in);
		}
		$owned = self::rows('deck_boards', 'owner', [$uid], IQueryBuilder::PARAM_STR_ARRAY);
		if ($action === 'oauth-owned-comments') {
			return CardCommentFixture::observe($in);
		}
		if ($action === 'oauth-owned-scope-seed') {
			if (!in_array((int)$in['boardId'], array_map('intval', array_column($owned, 'id')), true)) { throw new \RuntimeException('Scope fixture requires its own board'); }
			$stack = Server::get(StackService::class)->create('Q3 hidden destination', (int)$in['boardId'], 0);
			$cards = Server::get(CardService::class);
			$card = $cards->create('Q3 hidden source', $stack->getId(), 'plain', 0, $uid);
			$peer = $cards->create('Q3 hidden peer', $stack->getId(), 'plain', 1, $uid);
			$cards->assignDependentCard($card->getId(), $peer->getId());
			$label = Server::get(\OCA\Deck\Service\LabelService::class)->create('Q3 hidden label', 'abcdef', (int)$in['boardId']);
			return ['boardId' => (int)$in['boardId'], 'stackId' => $stack->getId(), 'cardId' => $card->getId(), 'peerId' => $peer->getId(), 'labelId' => $label->getId()];
		}
		if ($action === 'oauth-owned-clone-seed') {
			// #64: the source card gets a native color, and the empty board gets the list a cross-board clone lands in.
			if (!in_array((int)$in['emptyBoardId'], array_map('intval', array_column($owned, 'id')), true)) { throw new \RuntimeException('Clone fixture requires its own board'); }
			$mapper = Server::get(\OCA\Deck\Db\CardMapper::class);
			$card = $mapper->find((int)$in['cardId']);
			$card->setColor('ff0000');
			$mapper->update($card);
			$stack = Server::get(StackService::class)->create('Q3 clone destination', (int)$in['emptyBoardId'], 0);
			return ['destinationStackId' => $stack->getId()];
		}
		if ($action === 'oauth-owned-share-read') {
			// #64: the owner shares its board with another account for reading only (no edit, share or manage).
			if (!in_array((int)$in['boardId'], array_map('intval', array_column($owned, 'id')), true)) { throw new \RuntimeException('Share fixture requires its own board'); }
			$acl = $boards->addAcl((int)$in['boardId'], \OCA\Deck\Db\Acl::PERMISSION_TYPE_USER, (string)$in['with'], false, false, false);
			return ['aclId' => $acl->getId()];
		}
		if ($action === 'oauth-owned-cleanup') {
			foreach ($owned as $row) {
				if ((int)$row['deleted_at'] === 0) {
					$boards->delete((int)$row['id']);
				}
				$boards->deleteForce((int)$row['id']);
			}
			return ['cleaned' => self::rows('deck_boards', 'owner', [$uid], IQueryBuilder::PARAM_STR_ARRAY) === []];
		}
		if ($action !== 'oauth-owned-snapshot') {
			throw new \RuntimeException('Unknown owned OAuth Deck action');
		}
		$stacks = self::rows('deck_stacks', 'board_id', array_column($owned, 'id'));
		$cards = self::rows('deck_cards', 'stack_id', array_column($stacks, 'id'));
		$ids = array_column($cards, 'id');
		$links = [];
		foreach (Server::get(IRootFolder::class)->getUserFolder($uid)->getDirectoryListing() as $file) {
			if (!$file instanceof \OCP\Files\File) { continue; }
			foreach (Server::get(DeckShareProvider::class)->getSharesByPath($file) as $share) {
				$links[(int)$share->getId()] = ['id' => (int)$share->getId(), 'file' => (int)$share->getNodeId(),
					'card' => $share->getSharedWith(), 'permissions' => $share->getPermissions()];
			}
		}
		ksort($links);
		return ['boards' => array_column($owned, null, 'id'), 'stacks' => array_column($stacks, null, 'id'),
			'cards' => array_column($cards, null, 'id'), 'labels' => array_column(self::rows('deck_labels', 'board_id', array_column($owned, 'id')), null, 'id'),
			'labelsAssigned' => self::rows('deck_assigned_labels', 'card_id', $ids),
			'dependencies' => self::rows('deck_dependent_cards', 'card_id', $ids), 'links' => $links,
			'userShares' => array_values(array_filter(self::rows('share', 'uid_initiator', [$uid], IQueryBuilder::PARAM_STR_ARRAY,
				['id', 'share_type', 'share_with', 'file_source', 'permissions']), static fn (array $row): bool => (int)$row['share_type'] === IShare::TYPE_USER)),
			'files' => NativeFileTree::read($uid)];
	}

	/** @param string $table Native fixture table. @param string $column Exact owner/parent column. @param list<int|string> $values Owned IDs. @param int $type Array parameter type. @param list<string> $columns Safe projection. @return list<array<string,mixed>> Independent reads include trash and never write native SQL. */
	private static function rows(string $table, string $column, array $values, int $type = IQueryBuilder::PARAM_INT_ARRAY, array $columns = ['*']): array {
		if ($values === []) { return []; }
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select(...$columns)->from($table)->where($query->expr()->in($column, $query->createNamedParameter($values, $type)));
		$result = $query->executeQuery();
		try {
			$rows = $result->fetchAllAssociative();
			usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
			return $rows;
		}
		finally { $result->closeCursor(); }
	}
}
