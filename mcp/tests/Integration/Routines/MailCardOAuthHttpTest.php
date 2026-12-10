<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Routines;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Presentation\MailSaveMessages;
use OCA\Mcp\Tests\Integration\Deck\DeckFixture;
use OCA\Mcp\Tests\Integration\Mail\MailCellRows;
use OCA\Mcp\Tests\Integration\Mail\MailSinkSessions;
use OCA\Mcp\Tests\Integration\Mail\OAuthMailFixture;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** HTTP consent-issued OAuth creates one original attachment file and one shared Deck card, with native readbacks. */
#[Group('mail')]
final class MailCardOAuthHttpTest extends OAuthAccountTestCase {
	use MailCellRows;
	use MailSinkSessions;
	/** @return void Each step grant and shared acknowledgement are checked before either effect; replay creates nothing else. */
	public function testOAuthMailCardRevalidatesEveryStepAndCreatesOneFileAndCard(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Requires the existing combined Mail/Deck cell; absent Mail is not OAuth coverage');
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$mail = new OAuthMailFixture($this->uid);
		$board = null;
		$failure = null;
		try {
			Server::get(IConfig::class)->setUserValue($this->uid, 'core', 'lang', 'en');
			$client = $session->mcp($session->authorize());
			$account = $mail->seed(messages: true);
			$board = DeckFixture::run(DeckFixture::OWNER, 'oauth-board-seed', ['editor' => $this->uid]);
			$policy = Server::get(GrantPolicy::class);
			foreach ([['mail', 'read'], ['mail', 'read'], ['mail', 'save_attachments'], ['deck', 'read'], ['deck', 'create'], ['routines', 'mailtask']] as [$module, $grant]) {
				$policy->setGrant($this->uid, $module, $grant, true);
			}
			$folder = $this->mailbox($account, 'Attachments');
			$message = $this->subjects($folder)['Attachment csv'];
			$probe = $mail->imap();
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$path = '/q3-mail-card.csv';
			$cards = static fn (): array => DeckFixture::run(DeckFixture::OWNER, 'oauth-board-cards', $board);
			$snapshot = fn (): array => ['imap' => $probe->state(), 'cache' => $this->cacheHash($account), 'cards' => $cards(),
				'file' => $root->nodeExists(ltrim($path, '/')) ? hash('sha256', $root->get(ltrim($path, '/'))->getContent()) : null,
				'smtpSessions' => count($this->sinkSessions())];
			$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => $path, 'stackId' => $board['stackId'],
				'title' => 'Q3 OAuth mail card', 'note' => 'Check the cities'];
			$before = $snapshot();
			$plan = $client->tool('routines_create_mail_card', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$unshared = $client->tool('routines_create_mail_card', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			OAuthRefusal::tool($unshared);
			self::assertSame($before, $snapshot());
			$args['confirm_shared'] = true;
			foreach ([['mail', 'save_attachments'], ['deck', 'create']] as [$module, $grant]) {
				$plan = $client->tool('routines_create_mail_card', $args);
				self::assertTrue($plan->ok(), $plan->describe());
				$policy->setGrant($this->uid, $module, $grant, false);
				$denied = $client->tool('routines_create_mail_card', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
				OAuthRefusal::tool($denied, 'Revoked ' . $module . '.' . $grant . ' must prevent the routine effects');
				self::assertSame($before, $snapshot());
				$policy->setGrant($this->uid, $module, $grant, true);
			}
			$receipt = (new OAuthWriteLifecycle($this->uid, $client))->confirm('routines_create_mail_card', $args, 'routines', 'mailtask', $snapshot);
			self::assertSame('completed', $receipt->json()['status']);
			$file = $root->get(ltrim($path, '/'));
			self::assertSame(base64_decode('bm9tZTtjaWRhZGUNCkpv4287U+NvIFBhdWxvDQo=', true), $file->getContent());
			$afterCards = $cards();
			$created = array_values(array_diff_key($afterCards, $before['cards']));
			self::assertCount(1, $created);
			self::assertSame($this->uid, $created[0]['owner']);
			self::assertSame($args['title'], $created[0]['title']);
			$description = $created[0]['description'];
			self::assertStringContainsString('Check the cities', $description);
			self::assertStringContainsString('Attachment csv', $description);
			self::assertStringContainsString(ltrim($path, '/'), $description);
			self::assertMatchesRegularExpression('#/apps/mail/box/' . $folder . '/thread/' . $message . '$#m', $description);
			self::assertMatchesRegularExpression('#/f/' . (int)$file->getId() . '$#m', $description);
			self::assertSame($before['imap'], $probe->state());
			self::assertSame($before['cache'], $this->cacheHash($account));
			self::assertSame($before['smtpSessions'], count($this->sinkSessions()));
			$applied = $snapshot();
			// An occupied destination refuses even the preview. Make a fresh plan while vacant, then put the same
			// native file back before confirmation: this proves the specific preflight refusal, not a stale-plan error.
			$fileId = (int)$file->getId();
			$file->move($root->getPath() . '/q3-mail-card-held.csv');
			try {
				$newPlan = $client->tool('routines_create_mail_card', $args);
				self::assertTrue($newPlan->ok(), $newPlan->describe());
				self::assertTrue($newPlan->structured()['requiresConfirmation']);
			} finally {
				$root->get('q3-mail-card-held.csv')->move($root->getPath() . $path);
			}
			self::assertSame($fileId, (int)$root->get(ltrim($path, '/'))->getId());
			$again = $client->tool('routines_create_mail_card', $args + ['confirm' => true, 'plan_state' => $newPlan->structured()['plan_state']]);
			OAuthRefusal::tool($again);
			self::assertSame('refused', $again->json()['status']);
			self::assertSame('file', $again->json()['refused_at']);
			self::assertSame(MailSaveMessages::occupied(), $again->json()['steps'][0]['message']);
			self::assertSame($applied, $snapshot(), 'The occupied destination must not create another file or card');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$cleanupFailure = null;
			foreach (['board' => static fn () => $board === null ? null : DeckFixture::run(DeckFixture::OWNER, 'oauth-board-cleanup', $board),
				'mail' => static fn () => $mail->close()] as $phase => $cleanup) {
				try {
					$cleanup();
				} catch (\Throwable $error) {
					$cleanupFailure ??= $error;
					@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 mail card cleanup] phase=%s class=%s code=%s\n", $phase, $error::class, (string)$error->getCode()), FILE_APPEND);
				}
			}
			$session->close($failure ?? $cleanupFailure);
			if ($failure === null && $cleanupFailure !== null) {
				throw $cleanupFailure;
			}
		}
	}
}
