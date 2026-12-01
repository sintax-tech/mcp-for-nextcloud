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

/** Four structure writes through real OAuth; native rows include trash, nested creations and another private owner. */
#[Group('deck')]
final class StructureOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Blueprints create exact children, and only empty owned containers may be soft-deleted. */
	public function testOAuthBoardAndStackLifecyclePreservesNonemptyAndForeignResources(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$before = $native();
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$board = $flow->confirm('deck_create_board', ['title' => 'Q3 OAuth blueprint', 'color' => 'aabbcc',
				'stacks' => [['title' => 'Q3 built list', 'cards' => [['title' => 'Q3 built card', 'description' => 'Blueprint bytes']]]]], 'deck', 'create', $native);
			self::assertTrue($board->json()['complete']);
			$id = (int)$board->json()['created']['board']['id'];
			$own = $native()[0];
			self::assertCount(count($before[0]['boards']) + 1, $own['boards']);
			self::assertArrayNotHasKey($id, $before[0]['boards']);
			self::assertSame($this->uid, $own['boards'][$id]['owner']);
			self::assertSame('Q3 OAuth blueprint', $own['boards'][$id]['title']);
			$builtStacks = array_values(array_filter($own['stacks'], static fn (array $row): bool => (int)$row['board_id'] === $id));
			self::assertCount(1, $builtStacks);
			self::assertSame('Q3 built list', $builtStacks[0]['title']);
			$builtCards = array_values(array_filter($own['cards'], static fn (array $row): bool => (int)$row['stack_id'] === (int)$builtStacks[0]['id']));
			self::assertCount(1, $builtCards);
			self::assertSame('Q3 built card', $builtCards[0]['title']);
			self::assertSame('Blueprint bytes', $builtCards[0]['description']);
			$oldStacks = $native()[0]['stacks'];
			$stack = $flow->confirm('deck_create_stack', ['boardId' => $f['boardId'], 'title' => 'Q3 extra empty list', 'order' => 2], 'deck', 'create', $native);
			$stackId = (int)$stack->json()['id'];
			self::assertSame('Q3 extra empty list', $native()[0]['stacks'][$stackId]['title']);
			self::assertCount(count($oldStacks) + 1, $native()[0]['stacks']);
			self::assertArrayNotHasKey($stackId, $oldStacks);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'delete', true);
			$state = $native();
			foreach ([['deck_delete_board', ['boardId' => $id]], ['deck_delete_stack', ['stackId' => $f['stackId']]],
				['deck_delete_board', ['boardId' => $foreign['emptyBoardId']]]] as [$tool, $args]) {
				OAuthRefusal::tool($client->tool($tool, $args + ['confirm' => true]));
				self::assertSame($state, $native(), 'Nonempty or foreign containers remain untouched');
			}
			$flow->confirm('deck_delete_stack', ['stackId' => $stackId], 'deck', 'delete', $native);
			self::assertGreaterThan(0, (int)$native()[0]['stacks'][$stackId]['deleted_at']);
			$flow->confirm('deck_delete_board', ['boardId' => $f['emptyBoardId']], 'deck', 'delete', $native);
			self::assertGreaterThan(0, (int)$native()[0]['boards'][$f['emptyBoardId']]['deleted_at']);
			self::assertSame($before[1], $native()[1], 'The other owner retains every native resource');
			self::assertSame($before[0]['files'], $native()[0]['files']);
		});
	}
}
