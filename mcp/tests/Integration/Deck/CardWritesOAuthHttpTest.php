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

/** Four card writes, with fresh native content/identity/trash and private-owner observations. */
#[Group('deck')]
final class CardWritesOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Create, edit, move and delete remain distinct confirmed effects, with stale/foreign refusals. */
	public function testOAuthCardLifecycleRetainsIdentityAndUnrelatedNativeRelations(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$baseline = $native();
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('deck_create_card', ['stackId' => $f['stackId'], 'title' => 'Q3 OAuth card',
				'description' => 'Initial OAuth description'], 'deck', 'create', $native);
			$id = (int)$created->json()['id'];
			$own = $native()[0];
			self::assertCount(count($baseline[0]['cards']) + 1, $own['cards']);
			self::assertArrayNotHasKey($id, $baseline[0]['cards']);
			self::assertSame('Q3 OAuth card', $own['cards'][$id]['title']);
			self::assertSame($this->uid, $own['cards'][$id]['owner']);
			self::assertSame('Initial OAuth description', $own['cards'][$id]['description']);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			$state = $native();
			OAuthRefusal::tool($client->tool('deck_edit_card', ['cardId' => $id, 'description' => 'Refused', 'lastModified' => 0, 'confirm' => true]));
			self::assertSame($state, $native());
			OAuthRefusal::tool($client->tool('deck_edit_card', ['cardId' => $foreign['cardId'], 'description' => 'Refused', 'confirm' => true, 'confirm_shared' => true]));
			self::assertSame($state, $native());
			$flow->confirm('deck_edit_card', ['cardId' => $id, 'description' => 'Revised OAuth description',
				'lastModified' => (int)$own['cards'][$id]['last_modified']], 'deck', 'edit', $native);
			$edited = $native()[0]['cards'][$id];
			self::assertSame('Q3 OAuth card', $edited['title']);
			self::assertSame('Revised OAuth description', $edited['description']);
			$flow->confirm('deck_move_card', ['cardId' => $id, 'stackId' => $f['targetStackId'], 'order' => 1], 'deck', 'move', $native);
			$moved = $native()[0]['cards'][$id];
			self::assertSame((int)$f['targetStackId'], (int)$moved['stack_id']);
			foreach (['id', 'owner', 'title', 'description', 'duedate', 'done', 'archived'] as $field) {
				self::assertSame($edited[$field], $moved[$field]);
			}
			$flow->confirm('deck_delete_card', ['cardId' => $id], 'deck', 'delete', $native);
			$after = $native();
			self::assertGreaterThan(0, (int)$after[0]['cards'][$id]['deleted_at']);
			self::assertSame('Revised OAuth description', $after[0]['cards'][$id]['description'], 'Native soft trash retains the intended card bytes');
			self::assertSame($baseline[0]['labelsAssigned'], $after[0]['labelsAssigned']);
			self::assertSame($baseline[0]['dependencies'], $after[0]['dependencies']);
			self::assertSame($baseline[1], $after[1]);
		});
	}
}
