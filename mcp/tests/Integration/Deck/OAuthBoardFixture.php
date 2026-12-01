<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\LabelService;
use OCA\Deck\Service\StackService;
use OCA\Deck\Db\CardMapper;
use OCP\Server;
use RuntimeException;

/** Native board lifecycle in the existing fresh Deck actor, shared with a disposable HTTP OAuth actor. */
final class OAuthBoardFixture {
	/** Not instantiated: the existing Deck actor invokes one action in its own request. */
	private function __construct() {
	}

	/**
	 * @param string $uid Bound native fixture owner; never the HTTP caller's session.
	 * @param string $action oauth-board-seed/read/cards/permission/cleanup.
	 * @param array<string,mixed> $in Disposable editor on seed; owned board/card ids afterwards.
	 * @return array<string,mixed> Native IDs or persistence observations, never MCP tool results.
	 */
	public static function run(string $uid, string $action, array $in): array {
		if ($uid !== DeckFixture::OWNER) {
			throw new RuntimeException('Only the fixture owner manages the OAuth board');
		}
		$boards = Server::get(BoardService::class);
		$boards->setUserId($uid);
		if ($action === 'oauth-board-seed') {
			if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', (string)($in['editor'] ?? '')) !== 1) {
				throw new RuntimeException('OAuth board requires a disposable OAuth editor');
			}
			$board = $boards->create('Q3 OAuth board ' . bin2hex(random_bytes(5)), $uid, '008800');
			try {
				$boards->addAcl($board->getId(), 0, $in['editor'], true, false, false);
				$stack = Server::get(StackService::class)->create('Q3 inbox', $board->getId(), 0);
				$card = Server::get(CardService::class)->create('Q3 preserved card', $stack->getId(), 'plain', 0, $uid);
				$labels = Server::get(LabelService::class);
				$keep = $labels->create('Q3 preserved label', '112233', $board->getId());
				$toggle = $labels->create('Q3 toggle label', '445566', $board->getId());
				Server::get(CardService::class)->assignLabel($card->getId(), $keep->getId());
				return ['boardId' => $board->getId(), 'stackId' => $stack->getId(), 'cardId' => $card->getId(),
					'keep' => $keep->getId(), 'toggle' => $toggle->getId()];
			} catch (\Throwable $failure) {
				$boards->delete($board->getId());
				$boards->deleteForce($board->getId());
				throw $failure;
			}
		}
		if ($action === 'oauth-board-read') {
			$card = Server::get(CardService::class)->find((int)$in['cardId']);
			$labels = array_map(static fn ($label): int => (int)$label->getId(), $card->getLabels());
			sort($labels);
			return ['id' => $card->getId(), 'owner' => $card->getOwner(), 'title' => $card->getTitle(),
				'description' => $card->getDescription(), 'stack' => $card->getStackId(), 'labels' => $labels,
				'done' => ($done = $card->getDone()) instanceof \DateTimeInterface ? $done->getTimestamp() : null, 'archived' => (bool)$card->getArchived(),
				'duedate' => ($due = $card->getDuedate()) instanceof \DateTimeInterface ? $due->getTimestamp() : null];
		}
		if ($action === 'oauth-board-cards') {
			$cards = [];
			foreach (Server::get(CardMapper::class)->findAll((int)$in['stackId']) as $card) {
				$cards[(int)$card->getId()] = ['id' => (int)$card->getId(), 'title' => $card->getTitle(),
					'owner' => $card->getOwner(), 'description' => $card->getDescription()];
			}
			ksort($cards);
			return $cards;
		}
		if ($action === 'oauth-board-cleanup') {
			$boards->delete((int)$in['boardId']);
			$boards->deleteForce((int)$in['boardId']);
			return ['cleaned' => true];
		}
		if ($action === 'oauth-board-permission') {
			foreach (Server::get(\OCA\Deck\Db\AclMapper::class)->findAll((int)$in['boardId']) as $acl) {
				if ($acl->getParticipant() === $in['editor']) {
					$boards->updateAcl($acl->getId(), (bool)$in['edit'], false, false);
					return ['updated' => true];
				}
			}
			throw new RuntimeException('Disposable OAuth editor ACL was not found');
		}
		throw new RuntimeException('Unknown OAuth board fixture action');
	}
}
