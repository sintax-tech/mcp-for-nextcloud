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
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** OAuth endpoint-issued token, isolated Mail account, one SMTP sink message and one native Sent copy. */
#[Group('mail')]
final class SendOAuthHttpTest extends OAuthAccountTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @return void Denial, preview and revoked confirmation reach neither SMTP nor IMAP; one approved send does both. */
	public function testOAuthSendReachesTheLocalSinkOnceAndStoresOneSentCopy(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Requires the existing opt-in disposable Mail cell; no Mail OAuth proof outside it');
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$mail = new OAuthMailFixture($this->uid);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$account = $mail->seed();
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'mail', 'read', true);
			$probe = $mail->imap();
			$before = $probe->state();
			self::assertArrayHasKey('Sent', $before);
			$sessions = count($this->sinkSessions());
			$outbox = $this->select('mail_local_messages', 'account_id', $account, 'id');
			$subject = 'Q3 OAuth send ' . $this->uid;
			$args = ['account_id' => $account, 'to' => ['ok-q3@example.com'], 'cc' => ['cc-q3@example.com'],
				'bcc' => ['bcc-q3@example.com'], 'subject' => $subject, 'body' => 'Disposable SMTP sink only.'];
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('mail_send_message', $args, 'mail', 'send',
				fn (): array => ['imap' => $probe->state(), 'smtpSessions' => count($this->sinkSessions()),
					'outbox' => $this->select('mail_local_messages', 'account_id', $account, 'id')]);
			self::assertTrue($done->ok());
			$sent = $this->newSinkSessions($sessions, 1);
			self::assertCount(1, $sent, 'One confirmation hands exactly one message to the fixture sink');
			self::assertTrue($sent[0]['data']);
			self::assertTrue($sent[0]['answered']);
			self::assertSame($this->uid . '@example.com', $sent[0]['from']);
			self::assertSame(['ok-q3@example.com', 'cc-q3@example.com', 'bcc-q3@example.com'], array_column($sent[0]['rcpt'], 'address'));
			self::assertStringContainsString('Subject: ' . $subject, $sent[0]['message']);
			self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $sent[0]['message']);
			$after = $probe->state();
			self::assertSame($before['Sent']['exists'] + 1, $after['Sent']['exists']);
			$added = array_values(array_diff(array_keys($after['Sent']['flags']), array_keys($before['Sent']['flags'])));
			self::assertCount(1, $added);
			$copy = $probe->raw('Sent', $added[0]);
			self::assertStringContainsString('Subject: ' . $subject, $copy);
			self::assertMatchesRegularExpression('/^Bcc:.*bcc-q3@example[.]com/mi', $copy);
			unset($before['Sent'], $after['Sent']);
			self::assertSame($before, $after, 'Only the own Sent folder changed');
			self::assertSame($outbox, $this->select('mail_local_messages', 'account_id', $account, 'id'), 'No message remains queued in Outbox');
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
