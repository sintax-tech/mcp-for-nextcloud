<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\Server;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\Attributes\Group;

/** Native reply refusals after preview and uncertain SMTP results, through the real registry and Mail services. */
#[Group('mail')]
final class McpMailReplyTest extends IntegrationTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** Tool under test. */
	private const TOOL = 'mail_reply_message';

	/** @return void grant only the reply and the reading it requires in a Mail cell */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Opt-in disposable Mail cell only');
		}
		foreach (['send', 'read'] as $operation) {
			Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', $operation, true);
		}
	}

	/** @return void leave the grants as the other Mail tests expect */
	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			foreach (['send', 'read'] as $operation) {
				Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', $operation, false);
			}
		}
		parent::tearDown();
	}

	/** @return void changed UIDVALIDITY, mismatched cached/live Message-ID and a moved source all refuse before Outbox */
	public function testSourceChangesBetweenPreviewAndEffectNeverSend(): void {
		foreach (['generation', 'message-id', 'move'] as $mutation) {
			$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture');
			$source = $fixture['messages'][$fixture['source']];
			$args = ['message_id' => $source['id'], 'body' => 'Never sent after source changes.'];
			$plan = $this->call($args);
			$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
			$change = MailActor::run(MailActor::ALICE, 'reply-mutation', ['mutation' => $mutation, 'messageId' => $source['id']]);
			$imap = $this->imap();
			try {
				if ($mutation === 'generation') {
					$this->assertNotSame($change['before'], $change['after'], 'a genuinely new server UID generation');
					$this->assertSame($fixture['parent'], $imap->messageIds($fixture['source'])[$source['uid']], 'same UID and Message-ID cannot bypass UIDVALIDITY');
				} elseif ($mutation === 'message-id') {
					$this->assertSame('<changed@mcp-it.example>', $this->select('mail_messages', 'id', $source['id'], 'id')[0]['message_id']);
					$this->assertSame($fixture['parent'], $imap->messageIds($fixture['source'])[$source['uid']], 'live identity differs from cache in the same generation');
				} else {
					$cached = $this->select('mail_messages', 'id', $source['id'], 'id');
					if ($cached !== []) {
						$this->assertSame($this->mailbox($fixture['accountId'], $change['folder']), (int)$cached[0]['mailbox_id']);
					}
					$this->assertNotContains($fixture['parent'], $imap->messageIds($fixture['source']));
					$this->assertSame($fixture['parent'], $imap->messageIds($change['folder'])[$change['uid']]);
				}
				$before = $this->snapshot($fixture['accountId'], $imap);
				$refused = $this->call($args + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]);
				$message = $mutation === 'move' && $cached === [] ? MailMessages::messageNotFound() : MailMessages::messageChanged();
				$this->assertSame(['content' => [['type' => 'text', 'text' => $message]], 'isError' => true], $refused, $mutation);
				$this->assertSame($before, $this->snapshot($fixture['accountId'], $imap), "$mutation: nothing sent, saved or flagged");
			} finally {
				$imap->close();
			}
		}
	}

	/** @return void an altered reply requires a new preview and a foreign message is indistinguishable from missing */
	public function testChangedPlanAndForeignSourceHaveNoEffects(): void {
		$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture');
		$foreign = MailActor::run(MailActor::BOB, 'reply-fixture');
		$args = ['message_id' => $fixture['messages'][$fixture['source']]['id'], 'body' => 'Approved text.'];
		$plan = $this->call($args);
		$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
		$imap = $this->imap();
		try {
			$before = $this->snapshot($fixture['accountId'], $imap);
			$changed = $this->call(['body' => 'Unapproved text.'] + $args + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]);
			$this->assertSame(MailReplyMessages::planChanged(), $changed['structuredContent']['warnings'][0]['message']);
			$this->assertTrue($changed['structuredContent']['requiresConfirmation']);
			$theirs = $this->call(['message_id' => $foreign['messages'][$foreign['source']]['id'], 'body' => 'Not ours.']);
			$missing = $this->call(['message_id' => 987654321, 'body' => 'Not ours.']);
			$this->assertSame(['content' => [['type' => 'text', 'text' => MailMessages::messageNotFound()]], 'isError' => true], $theirs);
			$this->assertSame($missing, $theirs);
			$this->assertSame($before, $this->snapshot($fixture['accountId'], $imap));
		} finally {
			$imap->close();
		}
	}

	/** @return void refused and disconnected SMTP attempts retain their native status, never duplicate or mark Answered */
	public function testUncertainAndRefusedRepliesAreNotRetriedByTheWorker(): void {
		foreach (['quota@example.com' => ['refused', false, false, 10, false], 'drop@example.com' => ['uncertain', null, null, 13, true]] as $recipient => $expected) {
			$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture', ['recipient' => $recipient]);
			$args = ['message_id' => $fixture['messages'][$fixture['source']]['id'], 'body' => 'One attempt only.'];
			$imap = $this->imap();
			try {
				$before = $imap->state();
				$sessions = count($this->sinkSessions());
				$oldOutbox = $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id');
				$plan = $this->call($args);
				$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
				$done = $this->decoded($this->call($args + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]));
				$this->assertSame(array_slice($expected, 0, 3), [$done['outcome'], $done['sent'], $done['copiedToSent']]);
				$this->assertArrayNotHasKey('messageIdHeader', $done, 'no claimed successful Message-ID');
				$new = $this->newSinkSessions($sessions, 2);
				$this->assertCount(1, $new, 'no automatic second SMTP attempt');
				$this->assertSame([$recipient], array_column($new[0]['rcpt'], 'address'));
				$this->assertSame($expected[4], $new[0]['data']);
				$this->assertFalse($new[0]['answered'] ?? false, 'no successful final SMTP acknowledgement');
				if ($recipient === 'drop@example.com') {
					$this->assertStringContainsString('In-Reply-To: ' . $fixture['parent'], $new[0]['message']);
					$this->assertStringContainsString('References: ' . $fixture['parent'], $new[0]['message']);
				}
				$outbox = $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id');
				$this->assertCount(count($oldOutbox) + 1, $outbox, 'one retained local outgoing message');
				$row = $this->select('mail_local_messages', 'id', (int)$done['outboxId'], 'id');
				$this->assertCount(1, $row);
				$this->assertSame($expected[3], (int)$row[0]['status']);
				$this->assertNull($row[0]['send_at'], 'not scheduled for another attempt');
				$this->assertSame($fixture['parent'], $row[0]['in_reply_to_message_id']);
				$this->assertSame($before, $imap->state(), 'no Sent copy and no Answered flag on any copy');
				$cached = $this->cacheHash($fixture['accountId']);
				$this->assertSame(['flushed' => true], MailActor::run(MailActor::ALICE, 'outbox-flush'));
				$this->assertCount(1, $this->newSinkSessions($sessions, 2), 'running the real Outbox worker path cannot duplicate it');
				$this->assertSame($outbox, $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id'));
				$this->assertSame($before, $imap->state());
				$this->assertSame($cached, $this->cacheHash($fixture['accountId']));
			} finally {
				$imap->close();
			}
		}
	}

	/** @return void An accepted SMTP reply whose Sent copy fails reports that distinction and is unscheduled. */
	public function testReplyAcceptedBeforeSentCopyFails(): void {
		$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture');
		$account = $fixture['accountId'];
		$original = (int)$this->select('mail_accounts', 'id', $account, 'id')[0]['sent_mailbox_id'];
		$gone = $this->mailbox($account, $fixture['outside']);
		$imap = $this->imap();
		try {
			$imap->delete($fixture['outside']);
			$this->setSent($account, $gone);
			$args = ['message_id' => $fixture['messages'][$fixture['source']]['id'], 'body' => 'Accepted once.'];
			$sessions = count($this->sinkSessions());
			$plan = $this->call($args);
			$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
			$done = $this->decoded($this->call($args + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]));
			$this->assertSame(['sentNotCopied', true, false], [$done['outcome'], $done['sent'], $done['copiedToSent']]);
			$attempts = $this->newSinkSessions($sessions, 1);
			$this->assertCount(1, $attempts);
			$this->assertTrue($attempts[0]['answered']);
			$outbox = $this->select('mail_local_messages', 'id', (int)$done['outboxId'], 'id')[0];
			$this->assertNull($outbox['send_at']);
			$this->assertSame(11, (int)$outbox['status']);
		} finally {
			$this->setSent($account, $original);
			$imap->close();
		}
	}

	/** @return void Mail 6 can accept the reply and deliberately skip the copy to Sent. */
	public function testReplyWhenSentCopyIsDisabled(): void {
		if (getenv('MCP_IT_MAIL_VERSION') !== '6.0.1') {
			$this->markTestSkipped('Configurable Sent copy requires Mail 6.0.1.');
		}
		$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture');
		$account = $fixture['accountId'];
		$original = (bool)$this->select('mail_accounts', 'id', $account, 'id')[0]['save_sent_copy'];
		$imap = $this->imap();
		try {
			$this->setSaveSentCopy($account, false);
			$sentBefore = $imap->state()['Sent'];
			$sessions = count($this->sinkSessions());
			$args = ['message_id' => $fixture['messages'][$fixture['source']]['id'], 'body' => 'Accepted without a Sent copy.'];
			$plan = $this->call($args);
			$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
			$done = $this->decoded($this->call($args + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]));
			$this->assertSame(['sent', true, false], [$done['outcome'], $done['sent'], $done['copiedToSent']]);
			$this->assertSame(\OCA\Mcp\Modules\Mail\Presentation\MailSendMessages::sentWithoutCopy(), $done['message']);
			$this->assertArrayNotHasKey('outboxId', $done);
			$this->assertSame($sentBefore, $imap->state()['Sent']);
			$attempts = $this->newSinkSessions($sessions, 1);
			$this->assertCount(1, $attempts);
			$this->assertTrue($attempts[0]['answered']);
		} finally {
			$this->setSaveSentCopy($account, $original);
			$imap->close();
		}
	}

	/** @param int $account Synthetic account. @param bool $enabled Native setting. @return void */
	private function setSaveSentCopy(int $account, bool $enabled): void {
		$qb = $this->official()->getQueryBuilder();
		$qb->update('mail_accounts')
			->set('save_sent_copy', $qb->createNamedParameter($enabled, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($account, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @param int $account Synthetic account. @param int $mailbox Cell's Sent mailbox. @return void */
	private function setSent(int $account, int $mailbox): void {
		$qb = $this->official()->getQueryBuilder();
		$qb->update('mail_accounts')
			->set('sent_mailbox_id', $qb->createNamedParameter($mailbox, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($account, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * @param int $account native account
	 * @param ImapProbe $imap independent IMAP observation
	 * @return array<mixed> exhaustive state that a refused call must preserve
	 */
	private function snapshot(int $account, ImapProbe $imap): array {
		// The sink logs after closing the connection; allow its final write before comparing a refusal's state.
		usleep(300_000);
		return [$imap->state(), $this->cacheHash($account), $this->select('mail_local_messages', 'account_id', $account, 'id'), count($this->sinkSessions())];
	}

	/**
	 * @param array<string, mixed> $arguments tool arguments
	 * @return array<string, mixed> result in a fresh actor process, so no policy or message state is cached across calls
	 */
	private function call(array $arguments): array {
		return MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[self::TOOL, $arguments]]])[0]['result'];
	}
}
