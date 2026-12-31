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

/** Verifies native structure, audience, notifications and OAuth grant discovery. */
#[Group('deck')]
final class BoardCloneOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Prove the Deck clone through the app's ordinary OAuth endpoint. */
	public function testNativeBoardCopy(): void {
		$version = Server::get(\OCP\App\IAppManager::class)->getAppVersion('deck');
		if (version_compare($version, '1.18.5', '<')) {
			self::markTestSkipped('Native proof requires Deck 1.18.5 or later');
		}
		$this->withDeck(function (McpClient $client, array $own, array $other, \Closure $snapshot): void {
			$direct = $snapshot()[1]['boards'][$other['boardId']]['owner'];
			$source = DeckFixture::run($this->uid, 'oauth-owned-board-clone-seed', $own + ['recipient' => $direct]);
			$sourceRows = $snapshot()[0];
			$grants = Server::get(GrantPolicy::class);
			$tool = 'deck_clone_board';
			$input = ['board_id' => $own['boardId'], 'with_cards' => true,
				'with_assignments' => true, 'with_labels' => true, 'with_due_date' => true];
			$grants->setGrant($this->uid, 'deck', 'create', true);
			$grants->setGrant($this->uid, 'deck', 'share', false);
			self::assertNotContains($tool, $client->listToolNames());
			self::assertFalse($client->tool($tool, $input)->ok());
			$grants->setGrant($this->uid, 'deck', 'share', true);
			self::assertContains($tool, $client->listToolNames());
			$plan = $client->tool($tool, $input);
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
			self::assertSame($source['title'], $plan->structured()['board']['title']);
			self::assertSame(3, $plan->structured()['card_count']);
			self::assertSame(count($source['labels']), $plan->structured()['label_count']);
			self::assertSame(['Q3 inbox', 'Q3 target'], array_column($plan->structured()['lists'], 'title'));
			$recipients = [$direct, 'mcp-it-deck-editor', 'mcp-it-deck-reader'];
			self::assertEqualsCanonicalizing($recipients, array_column(array_filter($plan->structured()['people'], static fn (array $p): bool => $p['board_notice']), 'id'));
			self::assertSame([$direct], array_column(array_filter($plan->structured()['people'], static fn (array $p): bool => $p['assignment_notice']), 'id'));
			$approval = $input + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
			$shared = $client->tool($tool, $approval);
			self::assertTrue($shared->structured()['requiresConfirmation'] ?? false, $shared->describe());
			self::assertSame($sourceRows, $snapshot()[0]);
			$receipt = $client->tool($tool, $approval + ['confirm_shared' => true]);
			self::assertTrue($receipt->structured()['confirmed'] ?? false, $receipt->describe());
			$copyId = $receipt->structured()['board_id'];
			self::assertNotSame($own['boardId'], $copyId);
			$copy = DeckFixture::run($this->uid, 'oauth-owned-board-clone-read', ['boardId' => $copyId]);
			self::assertSame($plan->structured()['copy_title'], $copy['title']);
			self::assertSame($source, ['title' => $source['title']] + $copy);
			self::assertSame($source, DeckFixture::run($this->uid, 'oauth-owned-board-clone-read', $own));
			foreach ($recipients as $recipient) {
				$native = DeckFixture::run($this->uid, 'oauth-owned-members-read', ['boardId' => $copyId, 'recipient' => $recipient]);
				self::assertTrue($native['readable']);
				self::assertSame(1, $native['notifications'], $recipient);
			}
			$after = $snapshot()[0];
			// Deck's native clone emits a card event for the source, which may advance board/list modification timestamps.
			self::assertSame($sourceRows['cards'], array_intersect_key($after['cards'], $sourceRows['cards']));
			self::assertSame($sourceRows['labels'], array_intersect_key($after['labels'], $sourceRows['labels']));
			self::assertSame($sourceRows['dependencies'], $after['dependencies']);
			self::assertSame($sourceRows['links'], $after['links']);
			DeckFixture::run($direct, 'oauth-owned-share-read', $other + ['with' => $this->uid]);
			$foreign = ['board_id' => $other['boardId']];
			$plan = $client->tool($tool, $foreign);
			self::assertTrue($plan->structured()['original_owner_loses_access'] ?? false, $plan->describe());
			$receipt = $client->tool($tool, $foreign + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($receipt->structured()['confirmed'] ?? false, $receipt->describe());
			$access = DeckFixture::run($this->uid, 'oauth-owned-members-read', [
				'boardId' => $receipt->structured()['board_id'], 'recipient' => $direct,
			]);
			self::assertFalse($access['readable']);
		});
	}
}
