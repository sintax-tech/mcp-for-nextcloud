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

	/** @param string $tool MCP tool. @param array<string,mixed> $arguments Tool inputs. @return array<string,mixed> One tool result. */
	private function call(string $tool, array $arguments): array {
		return MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[$tool, $arguments]]])[0]['result'];
	}
}
