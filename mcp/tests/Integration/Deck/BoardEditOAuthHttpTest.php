<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Drives the real Deck board and list operations over OAuth. */
#[Group('deck')]
final class BoardEditOAuthHttpTest extends OAuthDeckTestCase {
	public function testNativeBoardManagement(): void {
		$this->withDeck(function (McpClient $client, array $own, array $other, \Closure $snapshot): void {
			$owner = $snapshot()[1]['boards'][$other['boardId']]['owner'];
			$baseline = DeckFixture::run($this->uid, 'oauth-owned-board-edit-seed', $own + ['recipient' => $owner]);
			$before = $snapshot()[0];
			$board = ['board_id' => $own['boardId']];
			$edit = $board + ['title' => 'Changed project', 'color' => 'aabbcc'];
			$grants = Server::get(GrantPolicy::class);
			self::assertFalse($grants->granted($this->uid, 'deck', 'boards'));
			self::assertFalse($client->tool('deck_edit_board', $edit)->ok());
			$grants->setGrant($this->uid, 'deck', 'boards', true);
			$this->write($client, 'deck_edit_board', $edit, true);

			$order = array_reverse($baseline['order']);
			self::assertCount(4, $order);
			$this->write($client, 'deck_reorder_stacks', $board + ['stack_ids' => $order]);
			$this->write($client, 'deck_set_board_archived', $board + ['archived' => true]);
			$rename = $board + ['stack_id' => $own['stackId'], 'title' => 'Triage'];
			$blocked = $client->tool('deck_edit_stack', $rename);
			self::assertTrue($blocked->isError(), $blocked->describe());
			$this->write($client, 'deck_set_board_archived', $board + ['archived' => false]);
			$this->write($client, 'deck_edit_stack', $rename);

			$after = $snapshot()[0];
			self::assertSame($own['boardId'], (int)$after['boards'][$own['boardId']]['id']);
			self::assertSame('Changed project', $after['boards'][$own['boardId']]['title']);
			self::assertSame('aabbcc', $after['boards'][$own['boardId']]['color']);
			self::assertSame('Triage', $after['stacks'][$own['stackId']]['title']);
			self::assertSame($before['cards'], $after['cards']);
			self::assertSame($before['labelsAssigned'], $after['labelsAssigned']);
			$native = DeckFixture::run($this->uid, 'oauth-owned-board-edit-observe', $own);
			self::assertSame($order, $native['order']);
			self::assertSame($baseline['acls'], $native['acls']);
			self::assertNotEmpty($native['assignees']);
			self::assertSame($baseline['assignees'], $native['assignees']);

			DeckFixture::run($owner, 'oauth-owned-board-edit-share', $other + ['recipient' => $this->uid]);
			$denied = $client->tool('deck_edit_board', ['board_id' => $other['boardId'], 'title' => 'Denied']);
			self::assertTrue($denied->isError(), $denied->describe());
		});
	}

	/** @param McpClient $client OAuth caller. @param string $tool Board write.
	 * @param array<string,mixed> $arguments Requested effect. @param bool $checkShared Verify the challenge explicitly.
	 * @return void Confirms a fresh plan and checks the native receipt. */
	private function write(McpClient $client, string $tool, array $arguments, bool $checkShared = false): void {
		$plan = $client->tool($tool, $arguments);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$approval = $arguments + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
		if ($checkShared) {
			$shared = $client->tool($tool, $approval);
			self::assertTrue($shared->structured()['requiresConfirmation'] ?? false, $shared->describe());
		}
		$receipt = $client->tool($tool, $approval + ['confirm_shared' => true]);
		self::assertTrue($receipt->structured()['confirmed'] ?? false, $receipt->describe());
	}
}
