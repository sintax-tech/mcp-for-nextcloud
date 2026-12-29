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

/** Exercises native comparison and alignment over the OAuth endpoint. */
#[Group('deck')]
final class LabelAlignmentOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Align two boards, leave an unmanaged board alone, and keep assigned label IDs on cards. */
	public function testAlignmentOverOAuth(): void {
		$this->withDeck(function (McpClient $client, array $own, array $other, \Closure $snapshot): void {
			$owner = $snapshot()[1]['boards'][$other['boardId']]['owner'];
			DeckFixture::run($owner, 'oauth-owned-share-read', $other + ['with' => $this->uid]);
			$reference = DeckFixture::run($this->uid, 'oauth-owned-alignment-reference');
			$args = ['reference_board_id' => $reference['boardId'],
				'board_ids' => [$own['boardId'], $own['emptyBoardId'], $other['boardId']]];
			$native = fn (int $id, array $cards = []): array => DeckFixture::run($this->uid, 'oauth-owned-alignment-inspect',
				['boardId' => $id, 'cardIds' => $cards]);
			$before = $native($own['boardId'], [$own['cardId'], $own['peerId']]);
			$foreignBefore = $snapshot()[1];
			$grants = Server::get(GrantPolicy::class);
			$grants->setGrant($this->uid, 'deck', 'read', true);
			$grants->setGrant($this->uid, 'deck', 'labels', true);
			$compare = $client->tool('deck_compare_labels', $args);
			self::assertTrue($compare->ok(), $compare->describe());
			self::assertContains('different_color', array_column($compare->structured()['boards'][0]['labels'], 'status'));
			$plan = $client->tool('deck_align_labels', $args);
			self::assertSame([$other['boardId']], $plan->structured()['not_changed'] ?? null, $plan->describe());
			self::assertSame(4, $plan->structured()['count']);
			$approval = fn (array $state): array => $args + ['confirm' => true, 'plan_state' => $state['plan_state']];
			$written = $client->tool('deck_align_labels', $approval($plan->structured()));
			self::assertSame(4, $written->structured()['batch']['applied'] ?? null, $written->describe());
			self::assertSame([$other['boardId']], $written->structured()['not_changed']);
			$after = $native($own['boardId'], [$own['cardId'], $own['peerId']]);
			self::assertSame($before['cards'], $after['cards']);
			$expected = array_column($native($reference['boardId'])['labels'], 'color', 'title');
			self::assertEquals($expected, array_column($after['labels'], 'color', 'title'));
			self::assertEquals($expected, array_column($native($own['emptyBoardId'])['labels'], 'color', 'title'));
			self::assertSame($foreignBefore, $snapshot()[1]);
			$again = $client->tool('deck_align_labels', $args);
			self::assertSame(0, $again->structured()['count']);
			$noop = $client->tool('deck_align_labels', $approval($again->structured()));
			self::assertTrue($noop->structured()['noop'] ?? false, $noop->describe());
			self::assertSame($after, $native($own['boardId'], [$own['cardId'], $own['peerId']]));
		});
	}
}
