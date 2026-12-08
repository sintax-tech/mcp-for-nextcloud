<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** DC-64 (#64): deck_clone_card copies a colored, labelled card to another board with Deck's own clone; the original stays. */
#[Group('deck')]
final class CardCloneOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void cross-board clone: copy with title, description, label and color; the original row and links untouched */
	public function testOAuthCloneAcrossBoardsKeepsTheColorAndLeavesTheOriginal(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$seed = DeckFixture::run($this->uid, 'oauth-owned-clone-seed', ['cardId' => $f['cardId'], 'emptyBoardId' => $f['emptyBoardId']]);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'read', true);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			$policy->setGrant($this->uid, 'deck', 'labels', true);
			$before = $native();
			$original = $before[0]['cards'][$f['cardId']];
			self::assertSame('ff0000', $original['color']);
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('deck_clone_card',
				['cardId' => $f['cardId'], 'stackId' => $seed['destinationStackId']], 'deck', 'create', $native);
			$receipt = $done->json();
			self::assertTrue($receipt['cloned']);
			self::assertTrue($receipt['colorApplied']);
			self::assertSame([[], []], [$receipt['missingLabels'], $receipt['missingAssignees']]);
			$after = $native();
			$id = (int)$receipt['id'];
			self::assertArrayNotHasKey($id, $before[0]['cards']);
			$copy = $after[0]['cards'][$id];
			self::assertSame([(int)$seed['destinationStackId'], 'Q3 source', 'Original description', 'ff0000', $this->uid],
				[(int)$copy['stack_id'], $copy['title'], $copy['description'], $copy['color'], $copy['owner']]);
			self::assertSame($original, $after[0]['cards'][$f['cardId']], 'the original card row is untouched');
			// A new Deck board already has its default labels; the clone adds exactly the label of the original.
			$labels = array_diff_key(array_filter($after[0]['labels'], static fn (array $label): bool => (int)$label['board_id'] === (int)$f['emptyBoardId']),
				$before[0]['labels']);
			self::assertSame(['Q3 preserved label'], array_values(array_column($labels, 'title')), 'Deck cloned the label onto the destination board');
			$assigned = array_values(array_filter($after[0]['labelsAssigned'], static fn (array $row): bool => (int)$row['card_id'] === $id));
			self::assertSame([(int)array_key_first($labels)], array_map('intval', array_column($assigned, 'label_id')));
			foreach (['labelsAssigned', 'dependencies'] as $kind) {
				$origin = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => (int)$row['card_id'] === (int)$f['cardId']));
				self::assertSame($origin($before[0][$kind]), $origin($after[0][$kind]), $kind . ' of the original');
			}
			self::assertSame($before[1], $after[1], 'the other account is untouched');
		});
	}

	/** @return void a master card on a board shared READ-ONLY clones into an own list; the copy keeps the owner and color of the master */
	public function testOAuthCloneFromAReadOnlySharedBoard(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$other = (string)array_values($native()[1]['boards'])[0]['owner'];
			DeckFixture::run($other, 'oauth-owned-clone-seed', ['cardId' => $foreign['cardId'], 'emptyBoardId' => $foreign['emptyBoardId']]);
			DeckFixture::run($other, 'oauth-owned-share-read', ['boardId' => $foreign['boardId'], 'with' => $this->uid]);
			$seed = DeckFixture::run($this->uid, 'oauth-owned-clone-seed', ['cardId' => $f['cardId'], 'emptyBoardId' => $f['emptyBoardId']]);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			$policy->setGrant($this->uid, 'deck', 'labels', true);
			$before = $native();
			$master = $before[1]['cards'][$foreign['cardId']];
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('deck_clone_card',
				['cardId' => $foreign['cardId'], 'stackId' => $seed['destinationStackId']], 'deck', 'create', $native);
			$receipt = $done->json();
			self::assertTrue($receipt['cloned']);
			self::assertTrue($receipt['colorApplied']);
			$after = $native();
			$copy = $after[0]['cards'][(int)$receipt['id']];
			self::assertSame([(int)$seed['destinationStackId'], 'Q3 source', 'ff0000', $other],
				[(int)$copy['stack_id'], $copy['title'], $copy['color'], $copy['owner']], 'the copy keeps the owner of the master');
			self::assertSame($master, $after[1]['cards'][$foreign['cardId']], 'the read-only master is untouched');
			self::assertSame(array_keys($before[1]['cards']), array_keys($after[1]['cards']), 'nothing is created on the read-only board');
		});
	}
}
