<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\{Server, Files\IRootFolder, App\IAppManager};
use PHPUnit\Framework\Attributes\Group;

/** Real Files bytes are copied into a native draft, never sent by the MCP attachment path. */
#[Group('mail')]
final class McpMailFilesDraftHttpTest extends ExclusionTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @return void Restore the new attachment permission and existing writes. */
	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			foreach (['draft', 'send', 'read'] as $operation) { Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', $operation, false); }
		}
		parent::tearDown();
	}
	/** @return void Both credential paths preserve the original and save one byte-exact attachment without SMTP. */
	public function testDraftCopiesExactFilesBytesWithoutSending(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') { self::markTestSkipped('Existing disposable Mail cells only'); }
		Server::get(IAppManager::class)->loadApp('mail');
		$version = Server::get(IAppManager::class)->getAppVersion('mail');
		self::assertSame(getenv('MCP_IT_MAIL_VERSION'), $version);
		self::assertTrue(\OCA\Mcp\Modules\Mail\Attaching\MailDraftFileSupport::kept($version));
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(self::ALICE, 'mail', 'draft', true);
		$policy->setGrant(self::ALICE, 'files', 'read', true);
		$root = Server::get(IRootFolder::class)->getUserFolder(self::ALICE)->newFolder($this->run);
		$expected = "%PDF-1.4\r\n%\xe2\xe3\xcf\xd3\r\nBinary proof \x00\xff\r\n%%EOF\r\n";
		$file = $root->newFile('proof.pdf', $expected);
		$path = '/' . $this->run . '/proof.pdf';
		$original = [$file->getId(), $file->getEtag(), $file->getContent()];
		$probe = $this->imap();
		$smtp = $this->sinkSessions();
		try {
			foreach (['basic', 'bearer'] as $kind) {
				$client = $this->mcp(self::ALICE, $kind);
				$args = ['account_id' => $this->account(self::ALICE), 'to' => ['bob@example.com'], 'subject' => 'Files proof ' . $kind,
					'body' => '<p>Review this draft before sending.</p>', 'html' => true, 'attachments' => [$path]];
				$before = $probe->state();
				$policy->setGrant(self::ALICE, 'mail', 'draft', false);
				$denied = $client->tool('mail_create_draft', $args);
				OAuthRefusal::rpc($denied, -32602, 'A missing draft grant hides the tool');
				self::assertSame('Unknown tool', $denied->body['error']['message']);
				self::assertSame($before, $probe->state());
				$policy->setGrant(self::ALICE, 'mail', 'draft', true);
				$plan = $client->tool('mail_create_draft', $args);
				self::assertTrue($plan->ok(), $plan->describe());
				self::assertSame($before, $probe->state());
				self::assertSame(strlen($expected), $plan->structured()['draft']['attachments'][0]['size']);
				$done = $client->tool('mail_create_draft', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
				self::assertTrue($done->ok(), $done->describe());
				$receipt = $done->json();
				self::assertTrue($receipt['attachmentsVerified']); self::assertFalse($receipt['sent']); self::assertNull($receipt['uid']);
				self::assertSame(hash('sha256', $expected), $receipt['attachments'][0]['sha256']);
				$after = $probe->state();
				$new = array_values(array_diff(array_keys($after['Drafts']['flags']), array_keys($before['Drafts']['flags'])));
				self::assertCount(1, $new);
				$mime = \Horde_Mime_Part::parseMessage($probe->raw('Drafts', $new[0]), ['forcemime' => true]);
				$attachments = array_values(array_filter($mime->getParts(), static fn (object $part): bool => $part->isAttachment()));
				self::assertCount(1, $attachments);
				self::assertSame('proof.pdf', $attachments[0]->getName()); self::assertSame($expected, $attachments[0]->getContents());
				self::assertSame($original, [$file->getId(), $file->getEtag(), $file->getContent()]);
				$policy->setGrant(self::ALICE, 'mail', 'send', true);
				$refused = $client->tool('mail_send_message', array_diff_key($args, ['html' => true]));
				if ($version === '6.0.1') {
					OAuthRefusal::rpc($refused, -32602, 'Direct send remains unavailable on this profile');
				} else {
					self::assertTrue($refused->isError(), $refused->describe());
					self::assertStringContainsString('draft', strtolower($refused->text()));
				}
				$policy->setGrant(self::ALICE, 'mail', 'read', true);
				$source = $this->messageIds($this->mailbox($this->account(self::ALICE), 'INBOX'));
				self::assertNotEmpty($source);
				$reply = $client->tool('mail_reply_message', ['message_id' => $source[0], 'body' => 'Reply proof', 'attachments' => [$path]]);
				self::assertTrue($reply->isError(), $reply->describe());
				self::assertStringContainsString('draft', strtolower($reply->text()));
				self::assertSame($after, $probe->state()); self::assertSame($smtp, $this->sinkSessions());
			}
		} finally { $probe->close(); }
	}
}
