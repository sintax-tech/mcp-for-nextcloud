<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Notifications;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCA\Notifications\Handler;
use OCP\App\IAppManager;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Server;

/** Consent/PKCE-issued OAuth can dismiss only the authenticated actor's opaque notification. */
final class DismissOAuthHttpTest extends OAuthAccountTestCase {
	/** @var IUser|null Independent fixture inbox whose rows must never change. */
	private ?IUser $other = null;

	/** @return void Remove the second fixture actor before the OAuth account cleanup. */
	protected function tearDown(): void {
		try {
			$this->other?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @return void Denial, preview and revocation preserve both inboxes; confirmation removes just one own row. */
	public function testOAuthDismissKeepsTheForeignInboxAndAnotherOwnRow(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('notifications'), 'The native Notifications app is required');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-inbox-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			$own = $this->notification($this->uid);
			$preserve = $this->notification($this->uid);
			$foreign = $this->notification($this->other->getUID());
			$beforeOther = $this->inbox($this->other->getUID());
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('notifications_dismiss', ['id' => $own],
				'notifications', 'dismiss', fn (): array => [$this->inbox($this->uid), $this->inbox($this->other->getUID())]);
			self::assertSame('dismissed', $done->json()['outcome']);
			self::assertFalse($done->json()['still_present']);
			self::assertSame([(string)$preserve], array_map('strval', array_column($this->inbox($this->uid), 'notification_id')));
			self::assertSame($beforeOther, $this->inbox($this->other->getUID()));
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'notifications', 'dismiss', true);
			$before = [$this->inbox($this->uid), $this->inbox($this->other->getUID())];
			$foreignReply = $client->tool('notifications_dismiss', ['id' => $foreign, 'confirm' => true]);
			$missingReply = $client->tool('notifications_dismiss', ['id' => 2147483000, 'confirm' => true]);
			self::assertTrue($foreignReply->ok(), 'An inaccessible notification has the published successful absent receipt');
			self::assertTrue($missingReply->ok());
			self::assertSame(self::absentEnvelope($missingReply, 2147483000), self::absentEnvelope($foreignReply, $foreign));
			$foreignReceipt = $foreignReply->json();
			$missingReceipt = $missingReply->json();
			self::assertIsArray($foreignReceipt);
			self::assertIsArray($missingReceipt);
			unset($foreignReceipt['id'], $missingReceipt['id']);
			self::assertSame($missingReceipt, $foreignReceipt);
			self::assertSame('absent', $foreignReceipt['outcome']);
			self::assertSame($before, [$this->inbox($this->uid), $this->inbox($this->other->getUID())]);
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param ToolReply $reply Successful absent receipt. @param int $submitted Caller-known id that the receipt echoes. @return string Full envelope retaining error/result shape, metadata and every field other than the echoed submitted id value. */
	private static function absentEnvelope(ToolReply $reply, int $submitted): string {
		$body = $reply->body;
		foreach ($body['result']['content'] ?? [] as $i => $block) {
			if (($block['type'] ?? null) !== 'text') { continue; }
			$receipt = json_decode($block['text'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame($submitted, $receipt['id']);
			$receipt['id'] = '<submitted id>';
			$body['result']['content'][$i]['text'] = json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		}
		if (isset($body['result']['structuredContent']['id'])) {
			self::assertSame($submitted, $body['result']['structuredContent']['id']);
			$body['result']['structuredContent']['id'] = '<submitted id>';
		}
		return (new ToolReply($reply->status, $body, ''))->fingerprint();
	}

	/** @param string $uid Fixture owner. @return int Native synthetic notification id. */
	private function notification(string $uid): int {
		$manager = Server::get(IManager::class);
		$notification = $manager->createNotification()->setUser($uid)->setApp('mcp')->setDateTime(new \DateTime())
			->setObject('q3_oauth', 'fixture')->setSubject('private fixture subject')->setMessage('private fixture message');
		return Server::get(Handler::class)->add($notification);
	}

	/** @param string $uid Fixture owner. @return list<array<string,mixed>> Exact native inbox rows, read without a MCP tool. */
	private function inbox(string $uid): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from('notifications')->where($query->expr()->eq('user', $query->createNamedParameter($uid)))->orderBy('notification_id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}
}
