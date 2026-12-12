<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Guide\ToolGuideNote;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, MailMessageToolsRegistryTest, MailTestModule};
use PHPUnit\Framework\TestCase;

/** Discovery must explain cache freshness without promising an IMAP synchronization deadline. */
final class MailSyncDiscoveryTest extends TestCase {
	/** @return void The actual tools/list descriptions include the delay, including reply by cached id. */
	public function testDiscoveryExplainsFreshnessAndLiveReads(): void {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		foreach (['read', 'read_attachments', 'save_attachments', 'send'] as $operation) {
			$policy->setGrant('alice', 'mail', $operation, true);
		}
		$apps = $this->createMock(\OCP\App\IAppManager::class);
		$apps->method('getAppVersion')->willReturn('5.12.5');
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(\OCP\IUserManager::class);
		$users->method('get')->willReturn($this->createMock(\OCP\IUser::class));
		$module = MailMessageToolsRegistryTest::module($this, new FakeMailMessageApp(), '5.12.5', $policy);
		$registry = new ToolRegistry([$module], $policy, $apps, $users, new \Psr\Log\NullLogger(), null, MailTestModule::capabilities($apps));
		$definitions = $registry->list('alice');
		$descriptions = array_column($definitions, 'description', 'name');
		foreach (['mail_list_mailboxes', 'mail_list_messages', 'mail_search_messages', 'mail_read_thread', 'mail_read_message',
			'mail_read_attachment', 'mail_save_attachment', 'mail_reply_message'] as $name) {
			self::assertArrayHasKey($name, $descriptions);
			self::assertStringContainsString('Very recent messages may be missing', $descriptions[$name]);
			self::assertStringContainsString('instance background jobs and Mail configuration', $descriptions[$name]);
			self::assertStringContainsString('no guaranteed delay', $descriptions[$name]);
			self::assertDoesNotMatchRegularExpression('/\b\d+\s+minutes?\b/i', $descriptions[$name]);
		}
		foreach (['mail_read_message', 'mail_read_attachment', 'mail_save_attachment', 'mail_reply_message'] as $name) {
			self::assertStringContainsString('message_id must already exist in the Mail cache', $descriptions[$name]);
		}
		self::assertStringContainsString('envelope from IMAP', $descriptions['mail_reply_message']);
		self::assertStringContainsString('searched on the mail server', $descriptions['mail_search_messages']);
		$guide = implode(' ', ToolGuideNote::visible($module->guideNotes(), $definitions));
		self::assertStringContainsString('Body searches contact IMAP but return only messages already in the Mail cache', $guide);
		self::assertStringNotContainsString('Only reading', $guide);
		self::assertStringNotContainsString('The Mail tools are read only', $guide);
	}
}
