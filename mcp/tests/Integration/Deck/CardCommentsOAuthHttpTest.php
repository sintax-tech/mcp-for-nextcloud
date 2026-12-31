<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Drives comment collaboration through real OAuth HTTP and verifies it in Deck's native reader. */
#[Group('deck')]
final class CardCommentsOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Separate grants, preview, same-card replies, stable order and native mention behavior. */
	public function testNativeCardCommentAndReply(): void {
		$this->withDeck(function (McpClient $client, array $own, array $foreign, \Closure $native): void {
			$other = (string)array_values($native()[1]['boards'])[0]['owner'];
			DeckFixture::run($this->uid, 'oauth-owned-share-read', ['boardId' => $own['boardId'], 'with' => $other]);
			$card = $own['cardId'];
			$read = ['card_id' => $card];
			$root = $read + ['message' => 'Hello @' . $other];
			$policy = Server::get(GrantPolicy::class);
			OAuthRefusal::rpc($client->tool('deck_list_comments', $read), -32602);
			OAuthRefusal::rpc($client->tool('deck_create_comment', $root), -32602);
			$policy->setGrant($this->uid, 'deck', 'comments.write', true);
			$plan = $client->tool('deck_create_comment', $root);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
			self::assertContains($other, array_column($plan->structured()['board']['members'], 'id'));
			self::assertSame([['type' => 'user', 'id' => $other]], $plan->structured()['mentions']);
			self::assertSame([], $this->nativeComments($card, $other)['comments']);
			OAuthRefusal::rpc($client->tool('deck_list_comments', $read), -32602);
			$done = $client->tool('deck_create_comment', $root + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($done->json()['confirmed'] ?? false, $done->describe());
			$id = $done->json()['comment']['id'];
			$nativeRoot = $this->nativeComments($card, $other);
			self::assertSame([$id], array_column($nativeRoot['comments'], 'id'));
			self::assertSame($root['message'], $nativeRoot['comments'][0]['message']);
			self::assertSame($this->uid, $nativeRoot['comments'][0]['actorId']);
			self::assertSame(0, $nativeRoot['mentionNotifications']);

			$badParent = $client->tool('deck_create_comment', ['card_id' => $own['peerId'], 'message' => 'Wrong card', 'reply_to' => $id]);
			self::assertTrue($badParent->isError(), $badParent->describe());
			$reply = $read + ['message' => 'Reply', 'reply_to' => $id];
			$replyPlan = $client->tool('deck_create_comment', $reply)->structured();
			$replyDone = $client->tool('deck_create_comment', $reply + ['confirm' => true, 'plan_state' => $replyPlan['plan_state']]);
			self::assertTrue($replyDone->json()['confirmed'] ?? false, $replyDone->describe());
			$replyId = $replyDone->json()['comment']['id'];
			self::assertSame($id, $replyDone->json()['comment']['reply_to']);
			$nativeReply = $this->nativeComments($card, $other);
			$byId = array_column($nativeReply['comments'], null, 'id');
			self::assertSame($id, $byId[$replyId]['replyTo']['id']);
			self::assertSame(0, $nativeReply['mentionNotifications']);
			self::assertSame('Original description', $native()[0]['cards'][$card]['description']);

			$policy->setGrant($this->uid, 'deck', 'comments.read', true);
			$page = $client->tool('deck_list_comments', $read + ['limit' => 1])->json();
			self::assertSame([$replyId], array_column($page['comments'], 'id'));
			self::assertSame(1, $page['next_offset']);
			$older = $client->tool('deck_list_comments', $read + ['limit' => 1, 'offset' => $page['next_offset']])->json();
			self::assertSame([$id], array_column($older['comments'], 'id'));
			self::assertNull($older['next_offset']);
			$hidden = $client->tool('deck_list_comments', ['card_id' => $foreign['cardId']]);
			$missing = $client->tool('deck_list_comments', ['card_id' => 2147483647]);
			self::assertTrue($hidden->isError(), $hidden->describe());
			self::assertSame($missing->fingerprint(), $hidden->fingerprint());
			$this->changeOwnComment($client, $card, $id, $replyId, $other);
		});
	}

	/** @param McpClient $client OAuth client for the comment author.
	 * @param int $card Admitted fixture card.
	 * @param int $root Original comment to edit and delete.
	 * @param int $reply Reply expected to survive deletion.
	 * @param string $recipient Synthetic board member mentioned in the edit.
	 * @return void Confirms edit and deletion through an independent native read. */
	private function changeOwnComment(McpClient $client, int $card, int $root, int $reply, string $recipient): void {
		$target = ['card_id' => $card, 'comment_id' => $root];
		$edit = ['card_id' => $card, 'comment_id' => $reply, 'message' => "Edited @{$recipient}"];
		$plan = $client->tool('deck_edit_comment', $edit);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		self::assertSame('Reply', $plan->structured()['before_message']);
		self::assertSame([['type' => 'user', 'id' => $recipient]], $plan->structured()['mentions']);
		self::assertSame([], $plan->structured()['notified_mentions']);
		$done = $client->tool('deck_edit_comment', $edit + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		self::assertTrue($done->json()['confirmed'] ?? false, $done->describe());
		$native = $this->nativeComments($card, $recipient);
		self::assertSame($edit['message'], array_column($native['comments'], 'message', 'id')[$reply]);
		self::assertSame(0, $native['mentionNotifications']);

		$plan = $client->tool('deck_delete_comment', $target);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$done = $client->tool('deck_delete_comment', $target + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		self::assertTrue($done->json()['deleted'] ?? false, $done->describe());
		$comments = $this->nativeComments($card, $recipient)['comments'];
		self::assertSame([$reply], array_column($comments, 'id'));
		self::assertArrayNotHasKey('replyTo', $comments[0]);

		$orphanEdit = ['card_id' => $card, 'comment_id' => $reply, 'message' => 'Edit after parent deletion'];
		$plan = $client->tool('deck_edit_comment', $orphanEdit);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$done = $client->tool('deck_edit_comment', $orphanEdit + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		self::assertFalse($done->json()['confirmed'] ?? true, $done->describe());
		self::assertSame('Nothing was changed. Nextcloud cannot edit a reply after its parent comment was deleted.', $done->json()['message']);
		self::assertSame($edit['message'], $this->nativeComments($card, $recipient)['comments'][0]['message']);
	}

	/** @param int $card Admitted fixture card.
	 * @param string $recipient Synthetic account mentioned by the actor.
	 * @return array<string,mixed> Deck's own published view together with native notification storage. */
	private function nativeComments(int $card, string $recipient): array {
		return DeckFixture::run($this->uid, 'oauth-owned-comments', ['cardId' => $card, 'recipient' => $recipient]);
	}
}
