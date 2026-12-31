<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{McpClient, OAuthRefusal};
use OCP\{IGroupManager, IUserManager, Server};
use PHPUnit\Framework\Attributes\Group;

/** Exercises board membership through OAuth and observes Deck's native effects in independent requests. */
#[Group('deck')]
final class BoardMembersOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Stable ACL IDs, share notification, assignment removal and surviving group access. */
	public function testBoardMembership(): void {
		$this->withDeck(function (McpClient $client, array $own, array $other, \Closure $native): void {
			$recipient = (string)array_values($native()[1]['boards'])[0]['owner'];
			$this->exercise($client, $own, $recipient);
		});
	}

	/** @param McpClient $client Board owner's OAuth connection.
	 * @param array<string,mixed> $own Deck fixture.
	 * @param string $recipient Existing disposable Deck account.
	 * @return void Compare the reported effect to native Deck state. */
	private function exercise(McpClient $client, array $own, string $recipient): void {
		$group = Server::get(IGroupManager::class)->createGroup('mcp-it-deck-members-' . bin2hex(random_bytes(5)));
		$account = Server::get(IUserManager::class)->get($recipient);
		self::assertNotNull($group);
		$group->addUser($account);
		try {
			$board = ['board_id' => $own['boardId']];
			$flags = ['edit' => true, 'share' => false, 'manage' => false];
			$direct = $board + ['type' => 'user', 'participant_id' => $recipient] + $flags;
			$observation = ['boardId' => $own['boardId'], 'cardId' => $own['cardId'], 'recipient' => $recipient];
			$observe = fn (): array => DeckFixture::run($this->uid, 'oauth-owned-members-observe', $observation);
			OAuthRefusal::rpc($client->tool('deck_add_member', $direct), -32602);
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'deck', 'share', true);

			$added = $this->write($client, 'deck_add_member', $direct);
			$id = $added['member']['acl_id'];
			self::assertSame(1, $observe()['notifications']);
			$changed = $this->write($client, 'deck_set_member_permissions', $board + ['acl_id' => $id, 'share' => true] + $flags);
			self::assertSame($id, $changed['member']['acl_id']);
			self::assertSame(1, $observe()['notifications']);
			self::assertTrue($client->tool('deck_add_member', $board + ['type' => 'user', 'participant_id' => $this->uid] + $flags)->isError());

			$this->write($client, 'deck_add_member', $board + ['type' => 'group', 'participant_id' => $group->getGID()] + $flags);
			$assigned = DeckFixture::run($this->uid, 'oauth-owned-members-assign', $observation);
			self::assertContains($recipient, $assigned['assigned']);
			$orphan = DeckFixture::run($this->uid, 'oauth-owned-members-orphan', ['cardId' => $own['peerId']] + $observation);
			self::assertContains($recipient, $orphan['assigned'], 'The native mapper left a real orphan assignment');
			$orphanStack = DeckFixture::run($this->uid, 'oauth-owned-members-orphan-stack',
				['cardId' => $own['keepId']] + $observation);
			self::assertSame(['archived' => true, 'assigned' => true], $orphanStack);
			$remove = $board + ['acl_id' => $id];
			$plan = $client->tool('deck_remove_member', $remove);
			self::assertSame([$own['cardId']], array_column($plan->structured()['assignments_removed'], 'id'));
			$receipt = $this->write($client, 'deck_remove_member', $remove);
			self::assertSame([['type' => 'group', 'id' => $group->getGID()]], $receipt['remaining_access']);
			$after = $observe();
			self::assertNotContains($id, $after['ids']);
			self::assertNotContains($recipient, $after['assigned']);
			self::assertTrue($after['readable']);
			$list = $client->tool('deck_list_members', $board)->structured();
			self::assertSame($this->uid, $list['owner']);
			self::assertSame('group_or_team', array_column($list['eligible_assignees'], 'access', 'id')[$recipient]);
		} finally {
			$group->delete();
		}
	}

	/** @return void Deck caps a share-only delegate and MCP reports the stored permissions. */
	public function testNativeShareOnlyDelegateCannotGrantManage(): void {
		$this->withDeck(function (McpClient $client, array $own, array $foreign, \Closure $native): void {
			$owner = (string)array_values($native()[1]['boards'])[0]['owner'];
			$account = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24)));
			self::assertInstanceOf(\OCP\IUser::class, $account);
			try {
				$board = $foreign['boardId'];
				DeckFixture::run($owner, 'oauth-owned-members-share', ['boardId' => $board, 'recipient' => $this->uid]);
				Server::get(GrantPolicy::class)->setGrant($this->uid, 'deck', 'share', true);
				$result = $this->write($client, 'deck_add_member', ['board_id' => $board, 'type' => 'user',
					'participant_id' => $account->getUID(), 'edit' => false, 'share' => false, 'manage' => true]);
				self::assertTrue($result['permissions_adjusted']);
				self::assertFalse($result['member']['permissions']['manage']);
			} finally {
				$account->delete();
			}
		});
	}

	/** @param McpClient $client OAuth client. @param string $tool Membership write.
	 * @param array<string,mixed> $args Validated target.
	 * @return array<string,mixed> Verified native write receipt. */
	private function write(McpClient $client, string $tool, array $args): array {
		$plan = $client->tool($tool, $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$done = $client->tool($tool, $args + ['confirm' => true, 'confirm_shared' => true,
			'plan_state' => $plan->structured()['plan_state']]);
		self::assertTrue($done->structured()['confirmed'] ?? false, $done->describe());
		return $done->structured();
	}
}
