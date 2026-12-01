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

/** A private native Mail account lets the HTTP consent user save a draft without changing seeded actors' passwords. */
#[Group('mail')]
final class DraftOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void A native IMAP oracle distinguishes denied/preview/revoked calls from the one confirmed append. */
	public function testOAuthDraftAppendsExactlyOneMessageInItsOwnMailbox(): void {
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
			$policy->setGrant($this->uid, 'mail', 'messages', true);
			$probe = $mail->imap();
			$before = $probe->state();
			self::assertArrayHasKey('Drafts', $before);
			$args = ['account_id' => $account, 'to' => ['fixture@example.com'], 'subject' => 'Q3 OAuth draft', 'body' => 'Only a disposable draft.'];
			(new OAuthWriteLifecycle($this->uid, $client))->confirm('mail_create_draft', $args, 'mail', 'draft', fn (): array => $probe->state());
			$after = $probe->state();
			self::assertSame($before['Drafts']['exists'] + 1, $after['Drafts']['exists']);
			$added = array_values(array_diff(array_keys($after['Drafts']['flags']), array_keys($before['Drafts']['flags'])));
			self::assertCount(1, $added);
			self::assertMatchesRegularExpression('/^Subject: Q3 OAuth draft\r?$/mi', $probe->raw('Drafts', $added[0]));
			unset($before['Drafts'], $after['Drafts']);
			self::assertSame($before, $after, 'No send or mutation of another folder');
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
