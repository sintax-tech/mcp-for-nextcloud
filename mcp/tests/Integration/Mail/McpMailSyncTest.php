<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Reading\MailSyncState;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Observes real IMAP delivery and Mail's native synchronization through the published registry. */
#[Group('mail')]
final class McpMailSyncTest extends IntegrationTestCase {
	use MailCellRows;

	/** @return void Explicit and inline refresh observe external delivery and share the same per-folder cooldown. */
	public function testRefreshReadsExternalDeliveryAndHonorsCooldown(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') { self::markTestSkipped('Mail integration cell required.'); }
		$uid = MailActor::ALICE;
		$policy = Server::get(GrantPolicy::class);
		$config = Server::get(IConfig::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		$policy->setGrant($uid, 'mail', 'read', true);
		$config->deleteUserValue($uid, 'mcp', MailSyncState::KEY);
		$account = $this->account($uid);
		$probe = $this->imap();
		try {
			$tree = $this->call('mail_list_mailboxes', ['account_id' => $account, 'live' => true]);
			self::assertTrue($tree['from_cache']);
			self::assertSame('synced', $tree['sync']['outcomes'][0]['outcome']);
			self::assertSame('mail_account', $tree['folder_tree_sync_source']);
			self::assertSame('mcp', $tree['mcp_folder_tree_sync_source']);
			foreach (['Reading' => false, 'Inbox' => true] as $name => $inline) {
				$box = $this->mailbox($account, $name === 'Inbox' ? 'INBOX' : $name);
				$subject = 'External freshness ' . bin2hex(random_bytes(6));
				$externalUid = $probe->append($name === 'Inbox' ? 'INBOX' : $name, "From: sender@example.com\r\nTo: alice@example.com\r\nDate: " . gmdate(DATE_RFC2822)
					. "\r\nMessage-ID: <" . bin2hex(random_bytes(9)) . "@example.com>\r\nSubject: $subject\r\n\r\nFreshness test\r\n");
				$query = ['mailbox_id' => $box, 'subject' => $subject];
				$before = $this->call('mail_search_messages', $query);
				self::assertTrue($before['from_cache']);
				self::assertSame([], $before['messages']);
				self::assertNull($before['folders'][0]['message_sync_age_seconds']);
				$args = ['scope' => 'mailbox', 'mailbox_id' => $box];
				if ($inline) {
					$after = $this->call('mail_list_messages', ['mailbox_id' => $box, 'sync_before' => true]);
					self::assertSame('synced', $after['sync']['outcomes'][0]['outcome']);
					$after = $this->call('mail_search_messages', $query);
				} else {
					self::assertSame('synced', $this->call('mail_sync', $args)['outcomes'][0]['outcome']);
					$after = $this->call('mail_search_messages', $query);
				}
				self::assertSame([$subject], array_column($after['messages'], 'subject'));
				self::assertSame('mcp', $after['folders'][0]['message_sync_source']);
				$proxy = new ImapProxy($account);
				try {
					self::assertSame('cooldown', $this->call('mail_sync', $args)['outcomes'][0]['outcome']);
					self::assertSame(0, $proxy->count('connect'));
				} finally {
					$proxy->close();
				}
				if (!$inline) {
					$vanished = $probe->append($name, "From: sender@example.com\r\nTo: alice@example.com\r\nDate: " . gmdate(DATE_RFC2822)
						. "\r\nMessage-ID: <" . bin2hex(random_bytes(9)) . "@example.com>\r\nSubject: Remove after sync\r\n\r\nTemporary\r\n");
					$config->deleteUserValue($uid, 'mcp', MailSyncState::KEY);
					self::assertSame('synced', $this->call('mail_sync', $args)['outcomes'][0]['outcome']);
					$probe->store($name, (string)$externalUid, '+FLAGS.SILENT (\\Seen)');
					$probe->store($name, (string)$vanished, '+FLAGS.SILENT (\\Deleted)', true);
					$rows = array_column($this->select('mail_messages', 'mailbox_id', $box, 'id'), null, 'uid');
					self::assertFalse((bool)$rows[$externalUid]['flag_seen']);
					self::assertArrayHasKey($vanished, $rows);
					$config->deleteUserValue($uid, 'mcp', MailSyncState::KEY);
					self::assertSame('synced', $this->call('mail_sync', $args)['outcomes'][0]['outcome']);
					$rows = array_column($this->select('mail_messages', 'mailbox_id', $box, 'id'), null, 'uid');
					self::assertTrue((bool)$rows[$externalUid]['flag_seen']);
					self::assertArrayNotHasKey($vanished, $rows);
				}
			}
			$box = $this->mailbox($account, 'Reading');
			$config->deleteUserValue($uid, 'mcp', MailSyncState::KEY);
			$apps = Server::get(\OCP\App\IAppManager::class);
			$apps->loadApp('mail');
			$mapper = Server::get(\OCA\Mail\Db\MailboxMapper::class);
			$folder = Server::get(\OCA\Mail\Service\MailManager::class)->getMailbox($uid, $box);
			$mapper->lockForNewSync($folder);
			try {
				$locked = $this->call('mail_sync', ['scope' => 'mailbox', 'mailbox_id' => $box])['outcomes'][0];
				self::assertSame($box, $locked['mailboxId']);
				self::assertSame('conflict', $locked['outcome']);
				self::assertTrue($locked['retryable']);
				self::assertSame('mailbox_locked', $locked['reason']);
				self::assertGreaterThan(0, $locked['retryAfterSeconds']);
				self::assertLessThanOrEqual(60, $locked['retryAfterSeconds']);
			} finally {
				$mapper->unlockFromNewSync($folder);
			}
		} finally {
			$probe->close();
			$config->deleteUserValue($uid, 'mcp', MailSyncState::KEY);
			$policy->setGrant($uid, 'mail', 'read', false);
		}
	}

	/** @param string $tool Name. @param array<string,mixed> $args Arguments. @return array<string,mixed> Native tool result. */
	private function call(string $tool, array $args): array {
		return $this->decoded(MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[$tool, $args]]])[0]['result']);
	}
}
