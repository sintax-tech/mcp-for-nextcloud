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
use OCA\Notifications\Handler;
use OCP\App\IAppManager;
use OCP\IDBConnection;
use OCP\Notification\IManager;
use OCP\Server;

/**
 * NS-57 (#57), #96: over consent/PKCE OAuth, notifications_send is denied until granted, sends one native
 * notification to the actor only on the authorized call — without a plan or a confirm argument —, renders it
 * through the app's notifier, shows it in notifications_list, refuses a link outside the instance, and
 * notifications_dismiss removes it.
 */
final class SendOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void the whole lifecycle of one own notification */
	public function testSendListAndDismissOneOwnNotification(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('notifications'), 'The native Notifications app is required');
		self::assertFalse(Server::get(GrantPolicy::class)->granted($this->uid, 'notifications', 'send'), 'notifications.send starts denied');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$initial = $this->everyRow();
			$arguments = ['subject' => 'Nightly batch done', 'message' => "3 items need review\nSee the folder.", 'link' => '/apps/files/'];
			$done = (new OAuthWriteLifecycle($this->uid, $client))->send('notifications_send', $arguments,
				'notifications', 'send', fn (): array => $this->everyRow());
			$receipt = $done->json();
			self::assertSame('sent', $receipt['outcome'], $done->describe());
			self::assertIsInt($receipt['id']);
			$rows = $this->rows($this->uid);
			self::assertCount(1, $rows);
			self::assertSame([(string)$receipt['id'], 'mcp', 'agent_message'], [(string)$rows[0]['notification_id'], $rows[0]['app'], $rows[0]['subject']]);
			self::assertStringEndsWith('/apps/files/', (string)$rows[0]['link']);
			self::assertCount(count($initial) + 1, $this->everyRow(), 'one notification, for the actor only');

			$stored = Server::get(Handler::class)->getById((int)$receipt['id'], $this->uid);
			$prepared = Server::get(IManager::class)->prepare($stored, 'en');
			self::assertSame('MCP for Cloud: Nightly batch done', $prepared->getParsedSubject());
			self::assertSame("3 items need review\nSee the folder.", $prepared->getParsedMessage());

			Server::get(GrantPolicy::class)->setGrant($this->uid, 'notifications', 'read', true);
			$listed = $client->tool('notifications_list', []);
			self::assertTrue($listed->ok(), $listed->describe());
			self::assertContains(['id' => $receipt['id'], 'app' => 'mcp'], array_map(static fn (array $item): array => ['id' => $item['id'], 'app' => $item['app']], $listed->json()['items']));

			// The lifecycle restores the grant it found (denied); grant it again for the refusal of a foreign link.
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'notifications', 'send', true);
			$before = $this->everyRow();
			$foreign = $client->tool('notifications_send', ['subject' => 'x', 'link' => 'https://evil.example/']);
			self::assertTrue($foreign->isError(), $foreign->describe());
			self::assertSame('The link must be a URL of this Nextcloud instance.', $foreign->text());
			self::assertSame($before, $this->everyRow());

			Server::get(GrantPolicy::class)->setGrant($this->uid, 'notifications', 'dismiss', true);
			$dismissed = $client->tool('notifications_dismiss', ['id' => $receipt['id'], 'confirm' => true]);
			self::assertTrue($dismissed->ok(), $dismissed->describe());
			self::assertSame('dismissed', $dismissed->json()['outcome']);
			self::assertSame([], $this->rows($this->uid));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid owner @return list<array<string,mixed>> native rows of the app mcp for that account */
	private function rows(string $uid): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from('notifications')->where($query->expr()->eq('user', $query->createNamedParameter($uid)))
			->andWhere($query->expr()->eq('app', $query->createNamedParameter('mcp')))->orderBy('notification_id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}

	/** @return list<array<string,mixed>> every native row of the app mcp, of every account */
	private function everyRow(): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('notification_id', 'user', 'subject')->from('notifications')->where($query->expr()->eq('app', $query->createNamedParameter('mcp')))
			->orderBy('notification_id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}
}
