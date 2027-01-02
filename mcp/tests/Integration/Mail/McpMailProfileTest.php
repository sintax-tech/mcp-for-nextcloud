<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Integration\{MailProfileAvailability, MailVersionProfile};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Compares the installed Mail profiles through the actor's real catalogue and IMAP server. */
#[Group('mail')]
final class McpMailProfileTest extends IntegrationTestCase {
	use MailCellRows;

	/** @return void Profile validation, deferred discovery and HTML/plain rendering on the same test corpus. */
	public function testPinnedProfileAndBodyReads(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			self::markTestSkipped('Mail integration cell required.');
		}
		$modern = preg_match('/^6\.\d+\.\d+$/D', (string)getenv('MCP_IT_MAIL_VERSION')) === 1;
		$apps = Server::get(IAppManager::class);
		$apps->loadApp('mail');
		self::assertSame($modern, Server::get(MailVersionProfile::class)->supported());
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible(MailActor::ALICE, true);
		$policy->setConnected(MailActor::ALICE, true);
		$policy->setGrant(MailActor::ALICE, 'mail', 'read', true);
		$proxy = null;
		try {
			$tools = array_column(MailActor::run(MailActor::ALICE, 'tools'), 'name');
			self::assertContains('mail_read_message', $tools);
			self::assertContains('mail_search_messages', $tools);
			self::assertContains('mail_list_tags', $tools);
			$reason = Server::get(MailProfileAvailability::class)->capabilityReason();
			if ($modern) {
				self::assertSame('mail_profile_deferred', $reason['code']);
				self::assertContains('mail_read_attachment', $reason['tools']);
				self::assertContains('mail_save_attachment', $reason['tools']);
				self::assertNotContains('mail_set_tags', $reason['tools']);
				self::assertNotContains('mail_search_messages', $reason['tools']);
				self::assertNotContains('mail_list_tags', $reason['tools']);
			}
			$account = $this->account(MailActor::ALICE);
			$subjects = $this->subjects($this->mailbox($account, 'Reading'));
			$tags = MailActor::run(MailActor::ALICE, 'calls', ['calls' => [['mail_list_tags', ['account_id' => $account]]]]);
			self::assertArrayHasKey('tags', json_decode($tags[0]['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
			self::assertArrayHasKey('HTML only', $subjects);
			self::assertArrayHasKey('With attachment', $subjects);
			$proxy = new ImapProxy($account);
			$calls = MailActor::run(MailActor::ALICE, 'calls', ['calls' => [
				['mail_read_message', ['message_id' => $subjects['HTML only']]],
				['mail_read_message', ['message_id' => $subjects['With attachment']]],
			]]);
			foreach ($calls as $call) {
				self::assertArrayHasKey('content', $call['result'], json_encode($call['result']));
				self::assertFalse($call['result']['isError'] ?? false, json_encode($call['result']));
			}
			$bodies = array_map(static fn (array $call): array => json_decode($call['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['message']['body'], $calls);
			self::assertSame('html', $bodies[0]['format']);
			self::assertSame('Hello reader', $bodies[0]['text']);
			self::assertSame('See the attached plan.', trim($bodies[1]['text']));
			self::assertSame(2, $proxy->count('connect'));
			self::assertGreaterThanOrEqual(2, $proxy->count('peek'));
			self::assertSame(0, $proxy->count('store') + $proxy->count('move') + $proxy->count('copy'));
		} finally {
			$proxy?->close();
			$policy->setGrant(MailActor::ALICE, 'mail', 'read', false);
		}
	}
}
