<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** HTTP OAuth reply proof prepared for the integrated MR-2: native thread headers, Sent and same-ID Answered effects. */
#[Group('mail')]
final class ReplyOAuthHttpTest extends OAuthAccountTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @return void Current reply/messages grants precede one native send; Reading/Archive copies change, Sent/Drafts originals do not. */
	public function testOAuthReplyHasNativeParentHeadersAndDeclaredAnsweredEffects(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Requires the existing opt-in disposable Mail cell; no Mail OAuth proof outside it');
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$mail = new OAuthMailFixture($this->uid);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$account = $mail->seed(messages: true);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'mail', 'read', true);
			$policy->setGrant($this->uid, 'mail', 'messages', true);
			$policy->setGrant($this->uid, 'mail', 'reply', true);
			$message = $this->subjects($this->mailbox($account, 'Reading'))['Thread start'];
			$probe = $mail->imap();
			$before = $probe->state();
			$smtp = count($this->sinkSessions());
			$outbox = $this->select('mail_local_messages', 'account_id', $account, 'id');
			$snapshot = fn (): array => ['imap' => $probe->state(), 'cache' => $this->cacheHash($account),
				'smtpSessions' => count($this->sinkSessions()), 'outbox' => $this->select('mail_local_messages', 'account_id', $account, 'id')];
			$args = ['message_id' => $message, 'body' => 'Q3 native OAuth reply', 'reply_all' => false];
			$unchanged = $snapshot();
			$plan = $client->tool('mail_reply_message', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertSame($unchanged, $snapshot());
			$policy->setGrant($this->uid, 'mail', 'messages', false);
			$refused = $client->tool('mail_reply_message', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			OAuthRefusal::tool($refused, 'Reply also requires current mail.messages');
			self::assertSame($unchanged, $snapshot());
			$policy->setGrant($this->uid, 'mail', 'messages', true);
			(new OAuthWriteLifecycle($this->uid, $client))->confirm('mail_reply_message', $args, 'mail', 'reply', $snapshot);
			$sent = $this->newSinkSessions($smtp, 1);
			self::assertCount(1, $sent);
			self::assertTrue($sent[0]['answered']);
			self::assertSame($this->uid . '@example.com', $sent[0]['from']);
			self::assertSame(['carol@example.com'], array_column($sent[0]['rcpt'], 'address'));
			$raw = $sent[0]['message'];
			self::assertMatchesRegularExpression('/^In-Reply-To:\s*<thread-start@mcp-it[.]example>\s*$/mi', $raw);
			self::assertMatchesRegularExpression('/^References:\s*<thread-start@mcp-it[.]example>\s*$/mi', $raw);
			self::assertStringContainsString('Q3 native OAuth reply', $raw);
			$after = $probe->state();
			foreach (['Reading', 'Archive'] as $folder) {
				$originalUid = array_search('<thread-start@mcp-it.example>', $probe->messageIds($folder), true);
				self::assertIsInt($originalUid);
				self::assertSame(['\\Answered'], $after[$folder]['flags'][$originalUid], 'Native reply marks the same Message-ID copies answered');
			}
			self::assertSame($before['Drafts'], $after['Drafts'], 'Native handler excludes Drafts even with the same Message-ID');
			foreach ($before['Sent']['flags'] as $uid => $flags) {
				self::assertSame($flags, $after['Sent']['flags'][$uid], 'The existing Sent copy is excluded from Answered');
			}
			self::assertSame($before['Sent']['exists'] + 1, $after['Sent']['exists']);
			$added = array_values(array_diff(array_keys($after['Sent']['flags']), array_keys($before['Sent']['flags'])));
			self::assertCount(1, $added);
			$copy = $probe->raw('Sent', $added[0]);
			self::assertStringContainsString('Q3 native OAuth reply', $copy);
			self::assertMatchesRegularExpression('/^In-Reply-To:\s*<thread-start@mcp-it[.]example>\s*$/mi', $copy);
			self::assertSame($outbox, $this->select('mail_local_messages', 'account_id', $account, 'id'));
			foreach (['Reading', 'Archive', 'Sent'] as $folder) {
				unset($before[$folder], $after[$folder]);
			}
			self::assertSame($before, $after, 'Other native mailboxes keep their state');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				$mail->close();
			} catch (\Throwable $cleanup) {
				if ($failure === null) {
					$failure = $cleanup;
					throw $cleanup;
				}
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Mail fixture cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			} finally {
				$session->close($failure);
			}
		}
	}
}
