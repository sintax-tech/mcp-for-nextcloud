<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Sends a real synchronized draft through the disposable Mail cell and its local SMTP sink. */
#[Group('mail')]
final class McpMailSendDraftTest extends IntegrationTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @return iterable<string,array{bool}> Formats exercised through the same native path. */
	public static function drafts(): iterable {
		yield 'plain' => [false];
		yield 'HTML and a Files attachment' => [true];
	}

	/**
	 * @param bool $html Whether to test a native HTML draft with a verified attachment.
	 * @return void A plan sends nothing, confirmation sends once, and the draft cannot be replayed.
	 */
	#[DataProvider('drafts')]
	public function testSynchronizedDraftIsSentOnceAfterConfirmation(bool $html): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Opt-in disposable Mail cell only');
		}
		$policy = Server::get(GrantPolicy::class);
		$actor = MailActor::ALICE;
		$account = $this->account($actor);
		$before = count($this->sinkSessions());
		$imap = $this->imap();
		try {
			$policy->setGrant($actor, 'mail', 'read', true);
			$policy->setGrant($actor, 'mail', 'draft', true);
			$token = bin2hex(random_bytes(6));
			$subject = 'PM-76 draft ' . $token;
			$create = ['account_id' => $account, 'to' => ['ok-draft@example.com'], 'subject' => $subject,
				'body' => $html ? '<p>Approved <strong>draft body.</strong></p>' : 'Approved draft body.'];
			$filename = 'pm76-' . $token . '.pdf';
			$bytes = "%PDF-1.4\r\n%\xe2\xe3\xcf\xd3\r\nDraft proof \x00\xff\r\n%%EOF\r\n";
			if ($html) {
				Server::get(IAppManager::class)->loadApp('mail');
				$file = Server::get(IRootFolder::class)->getUserFolder($actor)->newFile($filename, $bytes);
				$create += ['html' => true, 'attachments' => ['/' . $filename]];
			}
			$plan = $this->call('mail_create_draft', $create)['structuredContent'];
			$this->decoded($this->call('mail_create_draft', $create + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]));
			MailActor::run($actor, 'sync-drafts', ['accountId' => $account]);
			$id = $this->subjects($this->mailbox($account, 'Drafts'))[$subject];
			$args = [$html ? 'message_id' : 'draft_id' => $id];

			$policy->setGrant($actor, 'mail', 'send', false);
			self::assertSame(['refused' => true], $this->call('mail_send_draft', $args));
			$policy->setGrant($actor, 'mail', 'send', true);
			$beforePlan = $imap->state();
			$outboxBefore = $this->select('mail_local_messages', 'account_id', $account, 'id');
			$result = $this->call('mail_send_draft', $args);
			self::assertFalse($result['isError'] ?? false, json_encode($result));
			$preview = $result['structuredContent'];
			self::assertTrue($preview['requiresConfirmation']);
			self::assertSame($subject, $preview['mail']['subject']);
			self::assertSame(['ok-draft@example.com'], $preview['mail']['to']);
			if ($html) {
				self::assertTrue($preview['mail']['html']);
				self::assertSame([$filename], array_column($preview['attachments'], 'name'));
				self::assertSame([strlen($bytes)], array_column($preview['attachments'], 'size'));
			}
			self::assertSame($beforePlan, $imap->state());
			self::assertSame($outboxBefore, $this->select('mail_local_messages', 'account_id', $account, 'id'));
			self::assertSame($before, count($this->sinkSessions()));

			$confirmed = [$html ? 'draft_id' : 'message_id' => $id, 'confirm' => true, PlanState::ARGUMENT => $preview[PlanState::ARGUMENT]];
			$policy->setGrant($actor, 'mail', 'read', false);
			$refusal = $this->call('mail_send_draft', $confirmed);
			self::assertTrue(isset($refusal['refused']) || ($refusal['isError'] ?? false));
			self::assertSame($before, count($this->sinkSessions()));
			$policy->setGrant($actor, 'mail', 'read', true);
			$receipt = $this->decoded($this->call('mail_send_draft', $confirmed));
			self::assertSame([$id, 'sent', true, true], [$receipt['draftId'], $receipt['outcome'], $receipt['sent'], $receipt['copiedToSent']]);
			$session = $this->newSinkSessions($before, 1)[0];
			self::assertStringContainsString($subject, $session['message']);
			if ($html) {
				$mime = \Horde_Mime_Part::parseMessage($session['message']);
				$parts = $mime->getParts();
				self::assertCount(2, $parts);
				self::assertSame('multipart/alternative', $parts[0]->getType());
				$alternatives = $parts[0]->getParts();
				self::assertSame(['text/plain', 'text/html'], array_map(static fn (object $part): string => $part->getType(), $alternatives));
				self::assertStringContainsString('Approved draft body.', $alternatives[0]->getContents());
				self::assertStringContainsString('Approved <strong>draft body.</strong>', $alternatives[1]->getContents());
				self::assertSame($filename, $parts[1]->getName());
				self::assertSame($bytes, $parts[1]->getContents());
				self::assertSame($bytes, $file->getContent());
			} else {
				self::assertStringContainsString('Approved draft body.', $session['message']);
			}
			$after = $imap->state();
			self::assertSame($beforePlan['Sent']['exists'] + 1, $after['Sent']['exists']);
			self::assertSame($beforePlan['Drafts']['exists'] - 1, $after['Drafts']['exists']);
			self::assertTrue($this->call('mail_send_draft', $confirmed)['isError']);
			self::assertCount(1, $this->newSinkSessions($before, 1));
		} finally {
			$imap->close();
			foreach (['read', 'draft', 'send'] as $grant) {
				$policy->setGrant($actor, 'mail', $grant, false);
			}
		}
	}

	/** @return void The pinned profile preserves the same parent through IMAP, Mail's API and SMTP. */
	public function testThreadedDraftRoundTripOrExplicitRefusal(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Opt-in disposable Mail cell only');
		}
		$policy = Server::get(GrantPolicy::class);
		$actor = MailActor::ALICE;
		$fixture = MailActor::run($actor, 'reply-fixture');
		$account = $fixture['accountId'];
		$original = $fixture['messages'][$fixture['source']];
		$parent = $fixture['parent'];
		$args = ['account_id' => $account, 'reply_to_message_id' => $original['id'], 'reply_all' => true,
			'body' => 'Reply written as a draft.'];
		$imap = $this->imap();
		try {
			foreach (['read', 'draft', 'send'] as $grant) {
				$policy->setGrant($actor, 'mail', $grant, true);
			}
			$before = count($this->sinkSessions());
			$old = $imap->messageIds('Drafts');
			$plan = $this->call('mail_create_draft', $args);
			if (getenv('MCP_IT_MAIL_VERSION') !== '6.0.1') {
				$refusal = \OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages::threadUnsupported();
				self::assertSame($refusal, $plan['content'][0]['text']);
				self::assertSame($old, $imap->messageIds('Drafts'));
				$uid = $imap->append('Drafts', "From: alice@example.com\r\nTo: desk@example.com\r\nMessage-ID: <threaded-legacy@mcp-it.example>\r\n"
					. "In-Reply-To: $parent\r\nReferences: $parent\r\nSubject: Imported reply draft\r\n\r\nImported text.\r\n");
				$imap->store('Drafts', (string)$uid, '+FLAGS (\\Draft)');
				MailActor::run($actor, 'sync-drafts', ['accountId' => $account]);
				$id = $this->subjects($this->mailbox($account, 'Drafts'))['Imported reply draft'];
				self::assertSame($refusal, $this->call('mail_send_draft', ['draft_id' => $id])['content'][0]['text']);
				self::assertSame($before, count($this->sinkSessions()));
				return;
			}
			self::assertFalse($plan['isError'] ?? false, json_encode($plan));
			$plan = $plan['structuredContent'];
			self::assertSame($original['id'], $plan['answers']['messageId']);
			self::assertSame(['desk@example.com', 'team@example.org'], $plan['draft']['to']);
			self::assertSame(['carol@example.com', 'copy@example.com'], $plan['draft']['cc']);
			self::assertSame('Re: Reply native fixture', $plan['draft']['subject']);
			$this->decoded($this->call('mail_create_draft', $args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]));
			$created = array_diff_key($imap->messageIds('Drafts'), $old);
			self::assertCount(1, $created);
			$this->assertThreadHeaders($parent, $imap->raw('Drafts', (int)array_key_first($created)));

			MailActor::run($actor, 'sync-drafts', ['accountId' => $account]);
			$id = $this->subjects($this->mailbox($account, 'Drafts'))[$plan['draft']['subject']];
			$api = MailActor::run($actor, 'reopen-reply-draft', ['draftId' => $id, 'parentId' => $original['id']]);
			self::assertSame(200, $api['draftStatus']);
			self::assertSame($parent, $api['draft']['inReplyTo']);
			self::assertSame([$parent], $api['draft']['references']);
			self::assertSame(200, $api['threadStatus']);
			self::assertContains($id, array_column($api['thread'], 'databaseId'));

			$send = ['draft_id' => $id];
			$preview = $this->call('mail_send_draft', $send);
			self::assertFalse($preview['isError'] ?? false, json_encode($preview));
			self::assertSame($parent, $preview['structuredContent']['inReplyTo']);
			self::assertSame($before, count($this->sinkSessions()));
			$receipt = $this->decoded($this->call('mail_send_draft', $send + ['confirm' => true,
				PlanState::ARGUMENT => $preview['structuredContent'][PlanState::ARGUMENT]]));
			self::assertTrue($receipt['sent']);
			$sessions = $this->newSinkSessions($before, 1);
			self::assertCount(1, $sessions);
			$this->assertThreadHeaders($parent, $sessions[0]['message']);
			self::assertContains('\\Answered', $imap->state()[$fixture['source']]['flags'][$original['uid']]);

			$orphan = $imap->append('Drafts', "From: alice@example.com\r\nTo: desk@example.com\r\n"
				. "Message-ID: <orphan-draft@mcp-it.example>\r\nSubject: Reply with a missing original\r\n"
				. "In-Reply-To: <missing-original@mcp-it.example>\r\nReferences: <missing-original@mcp-it.example>\r\n\r\nDraft.\r\n");
			$imap->store('Drafts', (string)$orphan, '+FLAGS (\\Draft)');
			MailActor::run($actor, 'sync-drafts', ['accountId' => $account]);
			$orphanId = $this->subjects($this->mailbox($account, 'Drafts'))['Reply with a missing original'];
			$refused = $this->call('mail_send_draft', ['draft_id' => $orphanId]);
			self::assertTrue($refused['isError']);
			self::assertSame(\OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages::originalUnavailable(), $refused['content'][0]['text']);
			self::assertSame($before + 1, count($this->sinkSessions()));
		} finally {
			$imap->close();
			foreach (['read', 'draft', 'send'] as $grant) {
				$policy->setGrant($actor, 'mail', $grant, false);
			}
		}
	}

	/** @param string $parent Expected RFC Message-ID. @param string $raw Independent IMAP or SMTP source. @return void */
	private function assertThreadHeaders(string $parent, string $raw): void {
		$headers = \Horde_Mime_Headers::parseHeaders(preg_split('/\r?\n\r?\n/', $raw, 2)[0]);
		foreach (['In-Reply-To', 'References'] as $name) {
			self::assertSame($parent, (string)$headers->getHeader($name)?->value, $name);
		}
	}

	/** @param string $tool MCP tool. @param array<string,mixed> $arguments Tool inputs. @return array<string,mixed> One tool result. */
	private function call(string $tool, array $arguments): array {
		return MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[$tool, $arguments]]])[0]['result'];
	}
}
