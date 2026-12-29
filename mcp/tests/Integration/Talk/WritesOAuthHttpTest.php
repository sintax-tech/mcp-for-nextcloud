<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{McpClient, OAuthWriteLifecycle};
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;

/** All six Talk writes through real HTTP consent/PKCE, with native message/attendee/share readbacks. */
#[Group('talk')]
final class WritesOAuthHttpTest extends OAuthTalkTestCase {
	/** @return void Group/direct/reply/batch/attachment/quote effects are explicit and independent; no receipt substitutes for native state. */
	public function testOAuthTalkWritesHaveOneNativeEffectPerApprovedOperation(): void {
		$this->withTalk(function (McpClient $client, string $other, string $common, string $private, Closure $snapshot): void {
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$privateBefore = hash('sha256', json_encode([OAuthTalkFixture::messages($private), OAuthTalkFixture::attendees($private)], JSON_THROW_ON_ERROR));
			$beforeRooms = array_column(OAuthTalkFixture::ownedRooms([$this->uid, $other]), 'id');
			$name = 'Q3 ' . $this->uid . ' OAuth group';
			$group = $flow->confirm('talk_create_group', ['name' => $name, 'participants' => [$other]], 'talk', 'create', $snapshot)->json();
			self::assertSame([], $group['invitations_failed']);
			$rooms = OAuthTalkFixture::ownedRooms([$this->uid, $other]);
			self::assertCount(count($beforeRooms) + 1, $rooms);
			$created = array_values(array_filter($rooms, static fn (array $r): bool => $r['token'] === $group['conversation_token']));
			self::assertCount(1, $created);
			self::assertSame($name, $created[0]['name']);
			self::assertSame(\OCA\Talk\Room::TYPE_GROUP, (int)$created[0]['type']);
			self::assertEqualsCanonicalizing([$this->uid, $other], array_column(OAuthTalkFixture::attendees($group['conversation_token']), 'actor_id'));
			$direct = $flow->confirm('talk_message_user', ['user' => $other, 'message' => 'Q3 direct message'], 'talk', 'reply', $snapshot)->json();
			self::assertSame([$this->uid], $this->authorsOf($direct['conversation_token'], 'Q3 direct message'));
			self::assertEqualsCanonicalizing([$this->uid, $other], array_column(OAuthTalkFixture::attendees($direct['conversation_token']), 'actor_id'));
			$args = ['conversation_token' => $common, 'message' => 'Q3 first reply'];
			$first = $flow->confirm('talk_reply', $args, 'talk', 'reply', $snapshot)->json()['messageId'];
			self::assertSame([$this->uid], $this->authorsOf($common, 'Q3 first reply'));
			$second = $flow->confirm('talk_reply', ['conversation_token' => $common, 'message' => 'Q3 threaded reply', 'reply_to' => $first], 'talk', 'reply', $snapshot)->json()['messageId'];
			$thread = array_values(array_filter(OAuthTalkFixture::messages($common), static fn (array $m): bool => (int)$m['id'] === $second));
			self::assertCount(1, $thread);
			self::assertSame((int)$first, (int)$thread[0]['parent_id']);
			$batch = $flow->confirm('talk_send_batch', ['conversation_token' => $common, 'messages' => [['message' => 'Q3 batch one'], ['message' => 'Q3 batch two', 'reply_to' => $first]]], 'talk', 'reply', $snapshot)->json();
			self::assertSame([], $batch['failed']);
			self::assertCount(2, $batch['sent']);
			foreach (['Q3 batch one', 'Q3 batch two'] as $text) { self::assertSame([$this->uid], $this->authorsOf($common, $text)); }
			self::assertLessThan((int)$batch['sent'][1]['messageId'], (int)$batch['sent'][0]['messageId'], 'The native IDs follow the requested batch order');
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$file = $root->newFile('q3-attachment.txt', 'Q3 original bytes');
			$fileId = (int)$file->getId();
			$policy = Server::get(GrantPolicy::class);
			foreach ([['files', 'read'], ['files', 'share'], ['talk', 'reply']] as [$module, $op]) { $policy->setGrant($this->uid, $module, $op, true); }
			$beforeMessages = count(OAuthTalkFixture::messages($common));
			$attached = $flow->confirm('talk_attach_file', ['conversation_token' => $common, 'path' => '/q3-attachment.txt', 'message' => 'Q3 caption'], 'talk', 'attach', $snapshot)->json();
			self::assertTrue($attached['captionSent']);
			$shares = array_values(array_filter(Server::get(IManager::class)->getSharesBy($this->uid, IShare::TYPE_ROOM, $file, false, -1), static fn (IShare $s): bool => $s->getSharedWith() === $common));
			self::assertCount(1, $shares);
			$attachment = (int)$shares[0]->getId();
			self::assertSame((int)$attached['attachmentId'], $attachment);
			self::assertSame(\OCP\Constants::PERMISSION_READ, $shares[0]->getPermissions());
			self::assertSame($fileId, (int)$shares[0]->getNode()->getId());
			self::assertCount($beforeMessages + 2, OAuthTalkFixture::messages($common), 'One native attachment card and one separate caption');
			self::assertSame([$this->uid], $this->authorsOf($common, 'Q3 caption'));
			self::assertSame(1, $this->cardsOf($common, $attachment));
			$beforeShares = count($shares);
			$quoted = $flow->confirm('talk_quote_file', ['conversation_token' => $common, 'attachment_id' => $attachment, 'message' => 'Q3 quote caption'], 'talk', 'quote', $snapshot)->json();
			self::assertSame(2, $this->cardsOf($common, $attachment));
			self::assertCount($beforeShares, Server::get(IManager::class)->getSharesBy($this->uid, IShare::TYPE_ROOM, $file, false, -1), 'Quote reuses the native room share');
			$quotedRows = array_values(array_filter(OAuthTalkFixture::messages($common), static fn (array $m): bool => (int)$m['id'] === (int)$quoted['messageId']));
			self::assertCount(1, $quotedRows);
			$envelope = json_decode($quotedRows[0]['message'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame('Q3 quote caption', $envelope['parameters']['metaData']['caption']);
			self::assertSame('Q3 original bytes', $root->get('q3-attachment.txt')->getContent());
			self::assertSame($fileId, (int)$root->get('q3-attachment.txt')->getId());
			$policy->setGrant($this->uid, 'talk', 'reply', true);
			$policy->setGrant($this->uid, 'talk', 'attach', true);
			$policy->setGrant($this->uid, 'talk', 'quote', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('talk_reply', ['conversation_token' => $private, 'message' => 'Refused private room']));
			OAuthRefusal::tool($client->tool('talk_attach_file', ['conversation_token' => $common, 'path' => '/q3-attachment.txt']));
			OAuthRefusal::tool($client->tool('talk_quote_file', ['conversation_token' => $group['conversation_token'], 'attachment_id' => $attachment]));
			self::assertSame($before, $snapshot());
			self::assertSame($privateBefore, hash('sha256', json_encode([OAuthTalkFixture::messages($private), OAuthTalkFixture::attendees($private)], JSON_THROW_ON_ERROR)), 'The other private room is unchanged');
		});
	}

	/** @return void Five ordered text messages use one read-only plan and one receipt on the normal OAuth path. */
	public function testLt2SendsFiveMessagesInTwoCalls(): void {
		$this->withTalk(function (McpClient $client, string $other, string $common): void {
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'talk', 'reply', true);
			$before = OAuthTalkFixture::messages($common);
			$texts = array_map(static fn (int $index): string => 'LT-2 message ' . $index, range(1, 5));
			$args = ['conversation_token' => $common,
				'messages' => array_map(static fn (string $message): array => ['message' => $message], $texts)];
			$plan = $client->tool('talk_send_batch', $args);
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
			self::assertSame($before, OAuthTalkFixture::messages($common));
			$receipt = $client->tool('talk_send_batch', $args + ['confirm' => true]);
			self::assertTrue($receipt->ok(), $receipt->describe());
			$result = $receipt->json();
			self::assertSame([], $result['failed']);
			self::assertCount(5, $result['sent']);
			$ids = array_column($result['sent'], 'messageId');
			$recorded = array_column(OAuthTalkFixture::messages($common), null, 'id');
			self::assertCount(count($before) + 5, $recorded);
			self::assertSame($texts, array_map(static fn (int $id): string => $recorded[$id]['message'], $ids));
			self::assertSame(array_fill(0, 5, $this->uid), array_map(static fn (int $id): string => $recorded[$id]['actor_id'], $ids));
			$sorted = $ids;
			sort($sorted, SORT_NUMERIC);
			self::assertSame($sorted, $ids);
		});
	}

	/** @param string $token Owned room. @param string $text Expected synthetic text. @return list<string> Exactly matching native message authors. */
	private function authorsOf(string $token, string $text): array {
		return array_column(array_values(array_filter(OAuthTalkFixture::messages($token), static fn (array $m): bool => $m['message'] === $text)), 'actor_id');
	}

	/** @param string $token Owned room. @param int $attachment Native room share ID. @return int Native file_shared envelopes for this exact share. */
	private function cardsOf(string $token, int $attachment): int {
		return count(array_filter(OAuthTalkFixture::messages($token), static function (array $m) use ($attachment): bool {
			$envelope = json_decode($m['message'], true);
			return is_array($envelope) && ($envelope['message'] ?? null) === 'file_shared' && (int)($envelope['parameters']['share'] ?? 0) === $attachment;
		}));
	}
}
