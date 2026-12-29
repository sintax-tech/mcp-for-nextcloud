<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\{IConfig, Server};
use PHPUnit\Framework\Attributes\Group;

#[Group('deck')]
final class DeckTrashOAuthHttpTest extends OAuthDeckTestCase {
	public function testNativeArchiveAndTrashRoundTrip(): void {
		$config = Server::get(IConfig::class);
		$prior = $config->getAppValue('deck', 'trashRetentionHours', '');
		$config->setAppValue('deck', 'trashRetentionHours', '9');
		try {
			$this->withDeck($this->exercise(...));
		} finally {
			if ($prior === '') {
				$config->deleteAppValue('deck', 'trashRetentionHours');
			} else {
				$config->setAppValue('deck', 'trashRetentionHours', $prior);
			}
		}
	}

	private function exercise(McpClient $client, array $own, array $other, \Closure $native): void {
		$grants = Server::get(GrantPolicy::class);
		$grants->setGrant($this->uid, 'deck', 'read', true);
		$grants->setGrant($this->uid, 'deck', 'delete', true);
		$grants->setGrant($this->uid, 'deck', 'edit', true);
		$fixture = fn (string $action, array $args = []): array =>
			DeckFixture::run($this->uid, 'oauth-owned-trash-' . $action, $args + $own);
		$before = $fixture('metadata');
		self::assertTrue($fixture('archive', ['cardId' => $own['peerId']])['archived']);
		$board = ['board_id' => $own['boardId']];
		$archive = $client->tool('deck_list_archived', $board + ['limit' => 1]);
		self::assertSame([$own['peerId']], array_column($archive->structured()['items'] ?? [], 'id'), $archive->describe());
		$ordinary = $client->tool('deck_list_cards', ['stackId' => $own['stackId']]);
		self::assertFalse(!$ordinary->ok(), $ordinary->describe());
		self::assertNotContains($own['peerId'], array_column($ordinary->json()['cards'] ?? [], 'id'));

		$delete = $client->tool('deck_delete_card', ['cardId' => $own['cardId']]);
		self::assertArrayHasKey('restore_until', $delete->structured(), $delete->describe());
		$deletedCard = $client->tool('deck_delete_card', ['cardId' => $own['cardId'], 'confirm' => true]);
		self::assertFalse($deletedCard->isError(), $deletedCard->describe());
		self::assertWindow($deletedCard->json());
		$card = ['type' => 'card', 'id' => $own['cardId']];
		$fixture('delete-stack');
		$plan = $client->tool('deck_restore_item', $card);
		self::assertTrue($plan->isError(), $plan->describe());
		self::assertStringContainsString('Q3 inbox', $plan->text());
		self::assertArrayNotHasKey('requiresConfirmation', $plan->structured());

		$this->restore($client, 'stack', $own['stackId']);
		$trash = $client->tool('deck_list_deleted', $board);
		self::assertSame([$own['cardId']], array_column($trash->structured()['items'] ?? [], 'id'), $trash->describe());
		self::assertWindow($trash->structured()['items'][0]);
		$fixture('expire-card');
		$this->restore($client, 'card', $own['cardId'], expired: true);
		self::assertMetadata($before, $fixture('observe'));

		$edit = ['cardId' => $own['cardId'], 'description' => 'Edited completed card'];
		$edited = $client->tool('deck_edit_card', $edit + ['confirm' => true]);
		self::assertTrue($edited->ok(), $edited->describe());
		$afterEdit = $fixture('observe');
		$before['card']['description'] = $edit['description'];
		self::assertMetadata($before, $afterEdit);

		$fixture('delete-board');
		$boards = $client->tool('deck_list_deleted', []);
		self::assertSame([$own['boardId']], array_column($boards->structured()['items'] ?? [], 'id'), $boards->describe());
		$this->restore($client, 'board', $own['boardId']);
		self::assertMetadata($before, $fixture('observe'));

		$owner = (string)$native()[1]['boards'][$other['boardId']]['owner'];
		$foreign = fn (string $action, array $args = []): array =>
			DeckFixture::run($owner, 'oauth-owned-trash-' . $action, $args + $other);
		$foreign('share', ['recipient' => $this->uid]);
		$foreign('delete-card');
		$this->restore($client, 'card', $other['cardId'], true);
		$foreign('delete-board');
		$forbidden = $client->tool('deck_restore_item', ['type' => 'board', 'id' => $other['boardId']]);
		self::assertTrue($forbidden->isError(), $forbidden->describe());
		self::assertStringNotContainsString('Q3 native', $forbidden->text());

		$fixture('delete-card');
		$fixture('purge');
		$purged = $client->tool('deck_restore_item', $card);
		self::assertTrue($purged->isError(), $purged->describe());
		self::assertStringContainsString('permanently deleted', $purged->describe());
	}

	private function restore(McpClient $client, string $type, int $id, bool $shared = false, bool $expired = false): void {
		$args = ['type' => $type, 'id' => $id];
		$plan = $client->tool('deck_restore_item', $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		self::assertWindow($plan->structured());
		self::assertSame($expired, $plan->structured()['expired']);
		if ($expired) { self::assertStringContainsString('has passed', $plan->text()); }
		$approval = ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
		if ($shared) {
			$refused = $client->tool('deck_restore_item', $args + $approval);
			self::assertTrue($refused->structured()['requiresConfirmation'] ?? false, $refused->describe());
			$approval['confirm_shared'] = true;
		}
		$receipt = $client->tool('deck_restore_item', $args + $approval);
		self::assertTrue($receipt->structured()['confirmed'] ?? false, $receipt->describe());
		self::assertSame($id, $receipt->structured()['item']['id']);
		self::assertWindow($receipt->structured());
	}

	private static function assertWindow(array $item): void {
		self::assertSame(9 * 3600, strtotime($item['restore_until']) - strtotime($item['deleted_at']));
	}

	private static function assertMetadata(array $before, array $after): void {
		foreach (['id', 'title', 'description', 'duedate', 'startdate', 'done', 'labels', 'stackId'] as $key) {
			self::assertArrayHasKey($key, $before['card']);
			self::assertSame($before['card'][$key], $after['card'][$key], $key);
		}
		self::assertNotEmpty($before['assignees']);
		self::assertSame($before['assignees'], $after['assignees']);
		self::assertNotEmpty($before['comments']);
		self::assertSame($before['comments'], $after['comments']);
	}
}
