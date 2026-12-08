<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Routines;

use OCA\Deck\Db\CardMapper;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\StackService;
use OCA\Mcp\Tests\Integration\Deck\DeckFixture;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCP\Server;
use RuntimeException;

/**
 * The Deck side of the mail card scenario, run by the Deck fixture owner in a fresh CLI request of Deck/actor.php: a
 * board of the owner that Alice, who has the Mail account of the cell, may edit; the cards of its list as Deck keeps
 * them; and the removal of the board. Only Deck's own services and mapper are used; the routine is never called here.
 */
final class MailCardBoardFixture {
	/** Static actor fixture. */
	private function __construct() {
	}

	/**
	 * @param string $uid the Deck fixture actor of this request
	 * @param string $action mail-card-seed, mail-card-cards or mail-card-cleanup
	 * @param array<string, mixed> $in the board of an earlier seed, for cards and cleanup
	 * @return array<string, mixed> what was created or observed
	 * @throws RuntimeException when the actor is not the fixture owner or the action is unknown
	 */
	public static function run(string $uid, string $action, array $in): array {
		if ($uid !== DeckFixture::OWNER) {
			throw new RuntimeException('Only the Deck fixture owner keeps the mail card board');
		}
		$boards = Server::get(BoardService::class);
		$boards->setUserId($uid);
		return match ($action) {
			'mail-card-seed' => self::seed($boards, $uid),
			'mail-card-cards' => self::cards((int)$in['stackId']),
			'mail-card-cleanup' => self::cleanup($boards, (int)$in['boardId']),
			default => throw new RuntimeException('Unknown mail card fixture action'),
		};
	}

	/**
	 * One board of the owner with one list, which Alice may edit but not share or manage. When the list or the share
	 * with Alice fails, the board is removed through Deck again and the original failure is raised.
	 *
	 * @param BoardService $boards Deck's board service in the owner's session
	 * @param string $uid the owner
	 * @return array{boardId: int, stackId: int, owner: string} the board and its list
	 * @throws \Throwable the failure of the list or of the share, after the board was removed
	 */
	private static function seed(BoardService $boards, string $uid): array {
		$board = $boards->create('Mail cards ' . bin2hex(random_bytes(6)), $uid, '008800');
		try {
			$stack = Server::get(StackService::class)->create('Inbox', $board->getId(), 0);
			$boards->addAcl($board->getId(), 0, Fixtures::ALICE, true, false, false);
		} catch (\Throwable $failure) {
			try {
				self::cleanup($boards, $board->getId());
			} catch (\Throwable) {
				// The failure of the seed is what the test reports.
			}
			throw $failure;
		}
		return ['boardId' => $board->getId(), 'stackId' => $stack->getId(), 'owner' => $uid];
	}

	/**
	 * @param int $stackId the list of the seeded board
	 * @return array{cards: list<array{id: int, title: string, owner: string, description: string}>} every card Deck keeps in it
	 */
	private static function cards(int $stackId): array {
		$cards = array_map(static fn ($card): array => [
			'id' => (int)$card->getId(),
			'title' => (string)$card->getTitle(),
			'owner' => (string)$card->getOwner(),
			'description' => (string)$card->getDescription(),
		], Server::get(CardMapper::class)->findAll($stackId));
		return ['cards' => array_values($cards)];
	}

	/**
	 * @param BoardService $boards Deck's board service in the owner's session
	 * @param int $boardId the seeded board
	 * @return array{cleaned: bool} the board and its cards are gone
	 */
	private static function cleanup(BoardService $boards, int $boardId): array {
		$boards->delete($boardId);
		$boards->deleteForce($boardId);
		return ['cleaned' => true];
	}
}
