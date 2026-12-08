<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Label catalog writes use deck.labels independently, preserving cards and their other assigned labels. */
#[Group('deck')]
final class BoardLabelsOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Create/update/delete are observed in raw native catalog and assignment rows, never in the receipt alone. */
	public function testOAuthBoardLabelLifecycleKeepsOtherLabelsAndCards(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$baseline = $native();
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('deck_create_label', ['boardId' => $f['boardId'], 'title' => 'Q3 new OAuth label', 'color' => 'abcdef'], 'deck', 'labels', $native);
			$id = (int)$made->json()['label']['id'];
			self::assertCount(count($baseline[0]['labels']) + 1, $native()[0]['labels']);
			self::assertArrayNotHasKey($id, $baseline[0]['labels']);
			self::assertSame('Q3 new OAuth label', $native()[0]['labels'][$id]['title']);
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'deck', 'labels', true);
			$state = $native();
			OAuthRefusal::tool($client->tool('deck_create_label', ['boardId' => $f['boardId'], 'title' => 'Q3 new OAuth label']));
			self::assertSame($state, $native(), 'A duplicate title is not created again');
			OAuthRefusal::tool($client->tool('deck_update_label', ['labelId' => $foreign['keepLabelId'], 'title' => 'Refused']));
			self::assertSame($state, $native());
			$flow->confirm('deck_update_label', ['labelId' => $id, 'title' => 'Q3 renamed OAuth label', 'color' => 'fedcba'], 'deck', 'labels', $native);
			self::assertSame('Q3 renamed OAuth label', $native()[0]['labels'][$id]['title']);
			self::assertSame('fedcba', strtolower($native()[0]['labels'][$id]['color']));
			$flow->confirm('deck_edit_card_labels', ['cardId' => $f['cardId'], 'add' => [$id]], 'deck', 'edit', $native);
			$flow->confirm('deck_delete_label', ['labelId' => $id], 'deck', 'labels', $native);
			$after = $native();
			self::assertArrayNotHasKey($id, $after[0]['labels']);
			self::assertSame($baseline[0]['labelsAssigned'], $after[0]['labelsAssigned'], 'Only assignments of the deleted label are removed');
			foreach ($baseline[0]['cards'] as $cardId => $card) {
				foreach (['id', 'title', 'description', 'stack_id', 'deleted_at', 'done', 'archived'] as $field) {
					self::assertSame($card[$field], $after[0]['cards'][$cardId][$field]);
				}
			}
			self::assertSame($baseline[1], $after[1]);
		});
	}
}
