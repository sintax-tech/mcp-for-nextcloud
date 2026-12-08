<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\{PolicyWriter, ScopeItemsInaccessible};
use OCA\Mcp\Db\{PolicyStateMapper, ResourceScopeMapper};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Notifications\Handler as NativeNotifications;
use OCP\IConfig;
use OCP\Notification\IManager as NotificationManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Real scoped Mail through Basic/Bearer and registered workflow ports; no effect survives a revoked account scope. */
#[Group('mail')]
final class McpMailScopeHttpTest extends ExclusionTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @var array<string,string|null> original raw Mail grant overrides */
	private array $grantsBefore = [];
	/** @var list<string>|null previous Mail allow-list */
	private ?array $scopeBefore = null;
	/** Whether setup reached the disposable Mail cell. */
	private bool $mailReady = false;

	/** @return void preserve policy, grant only the operations exercised, and use the existing Mail cell */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') { self::markTestSkipped('Existing disposable Mail cells only'); }
		$this->scopeBefore = Server::get(ResourceScopeMapper::class)->forUser(self::ALICE)['mail']['items'] ?? null;
		$this->mailReady = true;
		foreach (['read', 'messages', 'attachments', 'flags', 'move', 'draft', 'send', 'reply', 'save'] as $operation) {
			$values = Server::get(IConfig::class)->getUserValueForUsers('mcp', 'grant_mail_' . $operation, [self::ALICE]);
			$this->grantsBefore[$operation] = $values[self::ALICE] ?? null;
			Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', $operation, true);
		}
	}

	/** @return void restore exact raw grants and prior scope, leaving native fixture cleanup to the disposable cell */
	protected function tearDown(): void {
		try {
			if ($this->mailReady) {
				$this->scope($this->scopeBefore);
				foreach ($this->grantsBefore as $operation => $value) {
					$value === null ? Server::get(PolicyWriter::class)->resetOverride(self::ALICE, 'mail', $operation)
						: Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', $operation, $value === '1');
				}
			}
		} finally { parent::tearDown(); }
	}

	/** @return void known hidden ids and missing ids have identical refusals; no native side effect occurs */
	public function testEveryMailDoorRechecksTheAccountScopeThroughBothCredentials(): void {
		$account = $this->account(self::ALICE);
		$attachment = $this->subjects($this->mailbox($account, 'Attachments'))['Attachment csv'];
		$probe = $this->imap();
		try {
			foreach (['basic', 'bearer'] as $kind) {
				$this->scope(['account:' . $account]);
				$fixture = MailActor::run(self::ALICE, 'reply-fixture');
				$source = $fixture['messages'][$fixture['source']];
				$target = $fixture['messages'][$fixture['outside']]['mailboxId'];
				$path = $this->path('home', 'scoped-' . $kind . '.csv');
				$this->makeFolder('home');
				$client = $this->mcp(self::ALICE, $kind);
				$accounts = $client->tool('mail_list_accounts');
				self::assertTrue($accounts->ok(), $accounts->describe());
				self::assertSame([$account], array_column($accounts->json()['accounts'], 'id'));
				foreach ([['mail_list_mailboxes', ['account_id' => $account]], ['mail_list_messages', ['mailbox_id' => $source['mailboxId']]],
					['mail_search_messages', ['account_id' => $account]], ['mail_read_message', ['message_id' => $source['id']]],
					['mail_read_thread', ['message_id' => $source['id']]], ['mail_read_attachment', ['message_id' => $attachment, 'attachment_id' => '2']]] as [$name, $args]) {
					$read = $client->tool($name, $args);
					self::assertTrue($read->ok(), $name . ': ' . $read->describe());
				}
				$writes = [
					'mail_create_draft' => ['account_id' => $account, 'to' => ['carol@example.com'], 'subject' => 'Scoped draft', 'body' => 'Draft'],
					'mail_send_message' => ['account_id' => $account, 'to' => ['carol@example.com'], 'subject' => 'Scoped send', 'body' => 'Send'],
					'mail_reply_message' => ['message_id' => $source['id'], 'body' => 'Reply'],
					'mail_set_flags' => ['message_id' => $source['id'], 'seen' => true],
					'mail_move_message' => ['message_id' => $source['id'], 'mailbox_id' => $target],
					'mail_save_attachment' => ['message_id' => $attachment, 'attachment_id' => '2', 'path' => $path],
				];
				$plans = [];
				foreach ($writes as $name => $args) {
					$plan = $client->tool($name, $args);
					self::assertTrue($plan->ok(), $name . ': ' . $plan->describe());
					$plans[$name] = $plan->structured();
				}
				$ports = MailActor::run(self::ALICE, 'scope-ports', ['messageId' => $attachment, 'path' => $path]);
				self::assertSame($attachment, $ports['card']['message']['id']);
				self::assertSame($attachment, $ports['savePlan']['messageId']);
				self::assertNotSame([], $ports['folders']);
				// Independent native cache oracle includes every owned mailbox added by SC-MB.
				$expectedItems = ['account:' . $account];
				foreach ($this->select('mail_mailboxes', 'account_id', $account, 'id') as $mailbox) {
					$expectedItems[] = 'mailbox:' . $account . ':' . (int)$mailbox['id'];
				}
				$actualItems = array_column($ports['admin']['items'], 'id');
				sort($expectedItems); sort($actualItems);
				self::assertSame($expectedItems, $actualItems);
				$before = [$probe->state(), $this->cacheHash($account), $this->select('mail_local_messages', 'account_id', $account, 'id')];
				$sessions = count($this->sinkSessions());
				$this->scope([]);
				self::assertSame([], $client->tool('mail_list_accounts')->json()['accounts']);
				$search = $client->tool('mail_search_messages');
				self::assertTrue($search->ok(), $search->describe());
				self::assertSame([], $search->json()['messages']);
				self::assertSame([], $search->json()['folders']);
				self::assertSame([], $search->json()['skippedFolders']);
				foreach (['mail_list_mailboxes' => ['account_id' => $account], 'mail_list_messages' => ['mailbox_id' => $source['mailboxId']],
					'mail_search_messages' => ['account_id' => $account], 'mail_read_message' => ['message_id' => $source['id']],
					'mail_read_thread' => ['message_id' => $source['id']], 'mail_read_attachment' => ['message_id' => $attachment, 'attachment_id' => '2'], ...$writes] as $name => $args) {
					$key = isset($args['account_id']) ? 'account_id' : (isset($args['message_id']) ? 'message_id' : 'mailbox_id');
					$hidden = $client->tool($name, $args);
					$missing = $client->tool($name, [$key => 2147483647] + $args);
					self::assertTrue($hidden->isError(), $name . ': ' . $hidden->describe());
					self::assertTrue($missing->isError(), $name . ': ' . $missing->describe());
					self::assertSame(200, $hidden->status);
					self::assertSame($missing->fingerprint(), $hidden->fingerprint(), $name);
				}
				foreach ($writes as $name => $args) {
					$confirm = ['confirm' => true];
					if (isset($plans[$name][PlanState::ARGUMENT])) { $confirm[PlanState::ARGUMENT] = $plans[$name][PlanState::ARGUMENT]; }
					$done = $client->tool($name, $args + $confirm);
					self::assertTrue($done->isError(), $name . ': ' . $done->describe());
				}
				$hidden = MailActor::run(self::ALICE, 'scope-ports', ['messageId' => $attachment, 'path' => $path, 'effects' => true]);
				$missing = MailActor::run(self::ALICE, 'scope-ports', ['messageId' => 2147483647, 'path' => $path, 'effects' => true]);
				self::assertSame($missing, $hidden, 'workflow ports do not disclose an out-of-scope source');
				self::assertSame([], $hidden['folders']);
				self::assertSame('failed', $hidden['saveStep']['status']);
				self::assertSame([], $hidden['saveStep']['ids']);
				self::assertContains('account:' . $account, array_column($hidden['admin']['items'], 'id'), 'admin enumeration is independent of MCP resource scope');
				self::assertFalse($this->exists(self::ALICE, $path));
				self::assertSame($before, [$probe->state(), $this->cacheHash($account), $this->select('mail_local_messages', 'account_id', $account, 'id')]);
				usleep(300_000);
				self::assertSame($sessions, count($this->sinkSessions()), 'late SMTP sessions cannot hide an unauthorized attempt');
			}
		} finally { $probe->close(); }
	}

	/** @return void a native foreign account and malformed collection ids cannot be selected */
	public function testTheWriterAcceptsOnlyOwnedCanonicalCollections(): void {
		$writer = Server::get(PolicyWriter::class);
		$this->scope(['account:' . $this->account(self::ALICE)]);
		$before = [Server::get(PolicyStateMapper::class)->state(), Server::get(ResourceScopeMapper::class)->forUser(self::ALICE)];
		try {
			$this->scope(['account:' . $this->account(self::BOB)]);
			self::fail('Foreign native account was selected');
		} catch (ScopeItemsInaccessible) { self::assertSame($before, [Server::get(PolicyStateMapper::class)->state(), Server::get(ResourceScopeMapper::class)->forUser(self::ALICE)]); }
		foreach (['account:01', 'mailbox:' . $this->account(self::ALICE) . ':01'] as $id) {
			try {
				$writer->setResourceScope($before[0]['revision'], 'admin', self::ALICE, 'mail', [$id]);
				self::fail('Noncanonical Mail item was selected');
			} catch (\InvalidArgumentException) { self::assertSame($before, [Server::get(PolicyStateMapper::class)->state(), Server::get(ResourceScopeMapper::class)->forUser(self::ALICE)]); }
		}
	}

	/** @return void selected source and Sent folders send once; D10 may flag an inaccessible copy without revealing it */
	public function testASelectedAccountStillPerformsOneNativeReply(): void {
		$account = $this->account(self::ALICE);
		$this->scope(['account:' . $account]);
		$probe = $this->imap();
		try {
			foreach (['basic', 'bearer'] as $kind) {
				$fixture = MailActor::run(self::ALICE, 'reply-fixture');
				$source = $fixture['messages'][$fixture['source']];
				$this->scope(['mailbox:' . $account . ':' . $source['mailboxId'], 'mailbox:' . $account . ':' . $fixture['messages']['Sent']['mailboxId']]);
				$args = ['message_id' => $source['id'], 'body' => 'Reply from selected folders'];
				$client = $this->mcp(self::ALICE, $kind);
				$plan = $client->tool('mail_reply_message', $args);
				self::assertTrue($plan->ok(), $plan->describe());
				self::assertStringNotContainsString($fixture['outside'], $plan->fingerprint());
				$hidden = $client->tool('mail_read_message', ['message_id' => $fixture['messages'][$fixture['outside']]['id']]);
				self::assertTrue($hidden->isError());
				$thread = $client->tool('mail_read_thread', ['message_id' => $source['id']]);
				self::assertTrue($thread->ok(), $thread->describe());
				self::assertStringNotContainsString($fixture['outside'], $thread->fingerprint());
				$sent = $probe->state()['Sent']['exists'];
				$sessions = count($this->sinkSessions());
				$done = $client->tool('mail_reply_message', $args + ['confirm' => true, PlanState::ARGUMENT => $plan->structured()[PlanState::ARGUMENT]]);
				self::assertTrue($done->ok(), $done->describe());
				self::assertSame(['sent', true, true], [$done->json()['outcome'], $done->json()['sent'], $done->json()['copiedToSent']]);
				self::assertCount(1, $this->newSinkSessions($sessions, 2));
				$after = $probe->state();
				self::assertSame($sent + 1, $after['Sent']['exists']);
				self::assertContains('\\Answered', $after[$fixture['source']]['flags'][$source['uid']]);
				self::assertContains('\\Answered', $after[$fixture['outside']]['flags'][$fixture['messages'][$fixture['outside']]['uid']], 'D10 native derived effect remains outside direct MCP access');
			}
		} finally { $probe->close(); }
	}

	/** @return void registered Mail notification scope protects real HTTP listing and dismiss after a fresh policy change */
	public function testNativeMailQuotasCannotEscapeThroughNotifications(): void {
		$config = Server::get(IConfig::class);
		foreach (['read', 'dismiss'] as $operation) {
			$old = $config->getUserValueForUsers('mcp', 'grant_notifications_' . $operation, [self::ALICE])[self::ALICE] ?? null;
			$this->later(static function () use ($old, $operation): void {
				$old === null ? Server::get(PolicyWriter::class)->resetOverride(self::ALICE, 'notifications', $operation)
					: Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'notifications', $operation, $old === '1');
			});
			Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'notifications', $operation, true);
		}
		$account = $this->account(self::ALICE);
		$handler = Server::get(NativeNotifications::class);
		$manager = Server::get(NotificationManager::class);
		$ids = [];
		foreach (['account_delegation', 'quota_depleted'] as $subject) {
			$n = $manager->createNotification()->setUser(self::ALICE)->setApp('mail')->setDateTime(new \DateTime())
				->setObject('quota', (string)$account)->setSubject($subject, ['id' => $account, 'account_email' => 'scope-secret@example.com'])
				->setMessage('scope-secret', ['quota' => 99]);
			$id = $handler->add($n);
			$this->later(static function () use ($handler, $id): void { $handler->deleteById($id, self::ALICE); });
			$ids[$subject] = $id;
		}
		foreach (['basic', 'bearer'] as $kind) {
			$client = $this->mcp(self::ALICE, $kind);
			$this->scope(['account:' . $account]);
			$list = $client->tool('notifications_list', ['limit' => 25]);
			self::assertTrue($list->ok(), $list->describe());
			self::assertContains($ids['quota_depleted'], array_column($list->json()['items'], 'id'));
			self::assertNotContains($ids['account_delegation'], array_column($list->json()['items'], 'id'));
			$plan = $client->tool('notifications_dismiss', ['id' => $ids['quota_depleted']]);
			self::assertTrue($plan->ok(), $plan->describe()); self::assertTrue($plan->structured()['found']);
			$this->scope([]);
			$hiddenPage = $client->tool('notifications_list', ['limit' => 1]);
			self::assertTrue($hiddenPage->ok(), $hiddenPage->describe());
			self::assertSame([], $hiddenPage->json()['items']); self::assertFalse($hiddenPage->json()['truncated']);
			$hidden = $client->tool('notifications_dismiss', ['id' => $ids['quota_depleted']])->structured();
			$missing = $client->tool('notifications_dismiss', ['id' => 2147483647])->structured();
			unset($hidden['id'], $missing['id']); self::assertSame($missing, $hidden); self::assertFalse($hidden['found']);
			$receipt = $client->tool('notifications_dismiss', ['id' => $ids['quota_depleted'], 'confirm' => true]);
			self::assertTrue($receipt->ok(), $receipt->describe()); self::assertSame('absent', $receipt->json()['outcome']);
			self::assertSame((string)$account, $handler->getById($ids['quota_depleted'], self::ALICE)->getObjectId(), 'hidden native row survives confirm');
			self::assertStringNotContainsString('scope-secret', $receipt->fingerprint());
		}
		$this->scope(['account:' . $account]);
		$done = $this->mcp(self::ALICE)->tool('notifications_dismiss', ['id' => $ids['quota_depleted'], 'confirm' => true]);
		self::assertTrue($done->ok(), $done->describe()); self::assertSame('dismissed', $done->json()['outcome']);
	}

	/** @param list<string>|null $items canonical whole-account identities; null means unrestricted @return void */
	private function scope(?array $items): void {
		Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', self::ALICE, 'mail', $items);
	}
}
