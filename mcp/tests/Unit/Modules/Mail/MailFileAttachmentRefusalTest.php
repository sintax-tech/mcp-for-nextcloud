<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, MailMessageToolsRegistryTest};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A Files attachment must never be silently discarded by a draft, send or reply. */
final class MailFileAttachmentRefusalTest extends TestCase {
	/** @return iterable<string,array{string,array<string,mixed>}> Calls whose attachments cannot be accepted. */
	public static function refusedCalls(): iterable {
		yield 'draft without Files read' => ['mail_create_draft', ['account_id' => 1, 'to' => ['bob@example.com'], 'subject' => 'Proof']];
		yield 'direct send is unavailable' => ['mail_send_message', ['account_id' => 1, 'to' => ['bob@example.com'], 'subject' => 'Proof', 'body' => 'See the file']];
		yield 'direct reply is unavailable' => ['mail_reply_message', ['message_id' => 50, 'body' => 'See the file']];
	}

	/**
	 * @param string $tool Published operation.
	 * @param array<string,mixed> $arguments Otherwise valid message arguments.
	 * @return void Every refusal occurs without an Outbox entry, sent message or saved draft.
	 */
	#[DataProvider('refusedCalls')]
	public function testAttachmentCannotBeIgnored(string $tool, array $arguments): void {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		foreach (['read', 'draft', 'send'] as $operation) {
			$policy->setGrant('alice', 'mail', $operation, true);
		}
		$policy->setGrant('alice', 'files', 'read', false);
		$app = (new FakeMailMessageApp())->withAccount(1, 'alice', 'Work', 'alice@example.com')
			->withFolder(1, ['id' => 5, 'name' => 'Drafts'])->withFolder(1, ['id' => 6, 'name' => 'Sent'])
			->withFolder(1, ['id' => 7, 'name' => 'INBOX'])->withMessage(7, ['id' => 50]);
		$app->accountSettings[1] = ['drafts' => 5, 'sent' => 6];
		$module = MailMessageToolsRegistryTest::module($this, $app, '5.12.5', $policy);
		try {
			$module->preview($tool, $arguments + ['attachments' => ['/proof.pdf']], 'alice');
			self::fail('The requested attachment was silently ignored.');
		} catch (ToolFailure $failure) {
			self::assertStringContainsString('attach', strtolower($failure->getMessage()));
			if ($tool !== 'mail_create_draft') {
				self::assertStringContainsString('draft', strtolower($failure->getMessage()));
			}
		}
		self::assertSame([], $app->outbox);
		self::assertSame([], $app->drafts);
	}
}
