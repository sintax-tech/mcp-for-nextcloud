<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailDraftDelivery, MailGateway, MailLocalAttachmentCopies, MailMessageGateway, MailSendOutbox};
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Sending\{MailDraftSnapshot, MailSendAccount, SendDraftHandler, SendDraftPlan, SendDraftPreview};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCP\App\IAppManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/** Drafts must come from the account's Drafts folder and confirmed sends must hold the lock. */
final class SendDraftAdmissionTest extends TestCase {
	/** @return void A message in another folder cannot be previewed as a draft. */
	public function testMessageOutsideDraftsIsRefusedBeforeContentRead(): void {
		[$app, $plan] = $this->plan();
		$app->withMessage(8, ['id' => 3]);

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailSendDraftMessages::unavailable());
		try {
			$plan->resolve('alice', 3);
		} finally {
			self::assertContains('Mailbox::getId', $app->journal->getArrayCopy());
			self::assertContains('MailAccount::getDraftsMailboxId', $app->journal->getArrayCopy());
		}
	}

	/** @return void Losing the lock returns busy without reading or staging the draft. */
	public function testUnheldLockReturnsBusyBeforeReadOrOutbox(): void {
		[$app, $plan] = $this->plan();
		$app->withMessage(9, ['id' => 3]);
		$locks = $this->createMock(ILockingProvider::class);
		$key = hash('sha256', 'mcp/mail/send-draft/alice/3');
		$locks->expects(self::once())->method('acquireLock')->with($key, ILockingProvider::LOCK_EXCLUSIVE);
		$locks->expects(self::once())->method('isLocked')->with($key, ILockingProvider::LOCK_EXCLUSIVE)->willReturn(false);
		$locks->expects(self::once())->method('releaseLock')->with($key, ILockingProvider::LOCK_EXCLUSIVE);
		$delivery = new MailDraftDelivery($app, new MailSendOutbox($app), new MailLocalAttachmentCopies($app));
		$handler = new SendDraftHandler($plan, $delivery, $locks);

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailSendDraftMessages::busy());
		try {
			$handler->handle(['draft_id' => 3, 'confirm' => true, PlanState::ARGUMENT => str_repeat('a', 64)], 'alice');
		} finally {
			self::assertSame([], $app->journal->getArrayCopy());
			self::assertSame([], $app->outbox);
		}
	}

	/** @return void The alias signs the same draft in preview and the confirmed send consumes it once. */
	public function testMessageIdCanPreviewAndConfirmTheSameDraft(): void {
		$source = $this->createMock(MailDraftSnapshot::class);
		$source->expects(self::exactly(3))->method('read')->with('alice',
			self::callback(static fn (array $found): bool => $found['message']->getId() === 3), 'alice@example.com')
			->willReturn([
				'generation' => '7', 'digest' => 'fixture-digest', 'plainAlternative' => null, 'attachments' => [],
				'fields' => ['to' => ['bob@example.com'], 'subject' => 'Draft', 'body' => 'Body', 'html' => false],
			]);
		[$app, $plans] = $this->plan($source);
		$app->withMessage(9, ['id' => 3]);
		$preview = new SendDraftPreview($plans);
		$alias = $preview->plan(['message_id' => 3], 'alice');
		self::assertSame($preview->plan(['draft_id' => 3], 'alice'), $alias);
		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects(self::once())->method('acquireLock')->with(hash('sha256', 'mcp/mail/send-draft/alice/3'), ILockingProvider::LOCK_EXCLUSIVE);
		$locks->method('isLocked')->willReturn(true);
		$delivery = new MailDraftDelivery($app, new MailSendOutbox($app), new MailLocalAttachmentCopies($app));
		$handler = new SendDraftHandler($plans, $delivery, $locks);
		$receipt = $handler->handle(['message_id' => 3, 'confirm' => true, PlanState::ARGUMENT => $alias[PlanState::ARGUMENT]], 'alice');
		$data = json_decode($receipt['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(3, $data['draftId']);
		self::assertSame('sent', $data['outcome']);
		self::assertCount(1, $app->outbox);
	}

	/** @return array{FakeMailMessageApp,SendDraftPlan} One owned account and an unreadable draft source. */
	private function plan(?MailDraftSnapshot $source = null): array {
		$app = (new FakeMailMessageApp())->withAccount(1, 'alice', 'Work', 'alice@example.com');
		$app->withFolder(1, ['id' => 8, 'name' => 'Inbox'])->withFolder(1, ['id' => 9, 'name' => 'Drafts'])
			->withFolder(1, ['id' => 10, 'name' => 'Sent']);
		$app->accountSettings[1] = ['drafts' => 9, 'sent' => 10];
		$config = (new InMemoryConfig())->mock($this);
		$grants = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$grants->setGrant('alice', 'mail', 'read', true);
		$accounts = new MailGateway($app);
		$messages = new MailMessageGateway($app);
		if ($source === null) {
			$source = $this->createMock(MailDraftSnapshot::class);
			$source->expects(self::never())->method('read');
		}
		return [$app, new SendDraftPlan($grants, new MailMessageLocator($accounts, $messages), new MailSendAccount($accounts, $messages),
			$source, new PlanState($config), $this->createStub(IAppManager::class))];
	}
}
