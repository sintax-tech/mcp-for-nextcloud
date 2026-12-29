<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Modules\Mail\Integration\MailFlagBatchSupport;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailMessages};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, LoginFactory, McpClient};
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * mail_set_flags_batch over the production endpoint, against the real Mail app and a real IMAP server (Mail cells only;
 * mail/seed-flags.sh seeds the folder "Flag list"). Every result is read back twice: on the server, by an IMAP client of
 * the test, and in the cache of the Mail app. A proxy between Mail and the server counts connections and loses one.
 */
#[Group('mail')]
final class McpMailFlagsBatchTest extends IntegrationTestCase {
	use MailCellRows;

	private const TOOL = 'mail_set_flags_batch';
	private const FOLDER = 'Flag list';

	private static ?Credential $credential = null;
	private int $own;
	private ImapProbe $imap;
	/** @var array<int, int> message id by the number in its subject */
	private array $ids = [];

	/** @return void runs only in a Mail cell; no message of the folder has a flag, on the server and in the cache */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Mail cell only (MCP_IT_WITH_MAIL=1)');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible(MailActor::ALICE, true);
		$policy->setConnected(MailActor::ALICE, true);
		$policy->setGrant(MailActor::ALICE, 'mail', 'flags', true);
		$policy->setGrant(MailActor::ALICE, 'mail', 'read', true);
		$this->own = $this->account(MailActor::ALICE);
		$this->imap = $this->imap();
		$this->clear();
		foreach ($this->subjects($this->mailbox($this->own, self::FOLDER)) as $subject => $id) {
			$this->ids[(int)substr($subject, 5)] = $id;
		}
	}

	/** @return void leaves alice without the grants, as the other Mail tests expect */
	protected function tearDown(): void {
		if (isset($this->imap)) {
			$this->imap->close();
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant(MailActor::ALICE, 'mail', 'flags', false);
			$policy->setGrant(MailActor::ALICE, 'mail', 'read', false);
		}
		parent::tearDown();
	}

	/** @return void the installed Mail has every call the list makes, and the tool follows the single one's grant */
	public function testTheInstalledMailServesTheTool(): void {
		Server::get(IAppManager::class)->loadApp('mail'); // as an HTTP request does; the test process has no app loaded
		$support = Server::get(MailFlagBatchSupport::class);
		$this->assertTrue($support->supports(MailFlagBatchSupport::KEY));
		$this->assertNull($support->capabilityReason());
		$this->assertContains(self::TOOL, array_column(MailActor::run(MailActor::ALICE, 'tools'), 'name'));
		Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', 'flags', false);
		$this->assertNotContains(self::TOOL, array_column(MailActor::run(MailActor::ALICE, 'tools'), 'name'));
		$refused = $this->call($this->list([1]));
		$this->assertFalse($refused->ok(), $refused->describe());
		$this->assertStringNotContainsString('List 1', $refused->describe());
	}

	/** @return void twenty messages, one plan, one confirmation and one connection; nothing else changes on the server */
	public function testTwentyMessagesAreMarkedReadOnOneConnection(): void {
		$list = $this->list(range(1, 20));
		$before = $this->imap->state();
		$proxy = new ImapProxy($this->own);
		try {
			$plan = $this->plan($list);
			$this->assertSame(0, $proxy->count('connect'), 'the plan never contacts the server');
			$this->assertSame('List 1', $plan['items'][0]['subject']);
			$receipt = $this->confirmed($list, $plan);
			$this->assertSame([1, 20], [$proxy->count('connect'), $proxy->count('store')]);
		} finally {
			$proxy->close();
		}
		$this->assertSame(['total' => 20, 'applied' => 20, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame(range(0, 19), $receipt['changed']);
		$this->assertMarked(range(1, 20));
		$after = $this->imap->state();
		unset($before[self::FOLDER], $after[self::FOLDER]);
		$this->assertSame($before, $after, 'no other folder was touched');
	}

	/** @return void messages already read count as applied, say so and are not stored; repeating the list changes nothing */
	public function testMessagesAlreadyReadAreLeftAsTheyAre(): void {
		$this->imap->store(self::FOLDER, $this->uids([2, 4]), '+FLAGS.SILENT (\\Seen)');
		$this->sync();
		$list = $this->list(range(1, 5));
		$receipt = $this->confirmed($list, $this->plan($list));
		$this->assertSame(5, $receipt['batch']['applied'], json_encode($receipt));
		$this->assertSame([[0, 2, 4], [1, 3]], [$receipt['changed'], $receipt['already_set']]);
		$current = $this->imap->state();
		$again = $this->confirmed($list, $this->plan($list));
		$this->assertSame([[], range(0, 4)], [$again['changed'], $again['already_set']]);
		$this->assertSame($current, $this->imap->state(), 'not even a modification sequence moved');
	}

	/** @return void a message deleted after the plan fails alone: gone from the server only, or from the Mail cache too */
	public function testAMessageDeletedAfterThePlanFailsAlone(): void {
		foreach ([31 => false, 32 => true] as $gone => $synchronized) {
			$list = $this->list([1, $gone, 2], ['seen' => true, 'flagged' => !$synchronized]);
			$plan = $this->plan($list);
			$this->imap->store(self::FOLDER, $this->uids([$gone]), '+FLAGS.SILENT (\\Deleted)', true);
			if ($synchronized) {
				$this->sync();
			}
			$receipt = $this->confirmed($list, $plan);
			$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 1, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
			$this->assertSame([1, MailMessages::messageNotFound()], [$receipt['failed'][0]['index'], $receipt['failed'][0]['reason']], "message $gone");
		}
		$this->assertMarked([1, 2]);
	}

	/** @return void the connection lost at the third change: that message is uncertain (the server did store it), the next ones are untouched */
	public function testAConnectionLostMidwayStopsTheList(): void {
		$list = $this->list(range(1, 6));
		$plan = $this->plan($list);
		$proxy = new ImapProxy($this->own, 3);
		try {
			$receipt = $this->confirmed($list, $plan);
			$this->assertSame([1, 3, 1], [$proxy->count('connect'), $proxy->count('store'), $proxy->count('cut')], 'nothing is retried');
		} finally {
			$proxy->close();
		}
		$this->assertSame(['total' => 6, 'applied' => 2, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 3], $receipt['batch'], json_encode($receipt));
		$this->assertSame([2, [3, 4, 5]], [$receipt['uncertain'][0]['index'], array_column($receipt['not_attempted'], 'index')]);
		$this->assertSame(MailFlagBatchMessages::stoppedUncertain(), $receipt['stopped']);
		$this->assertMarked([1, 2, 3], [1, 2]);
	}

	/** @return void a message of another folder, or of somebody else, refuses the list with its position and no name */
	public function testAMessageFromElsewhereRefusesTheList(): void {
		$before = $this->imap->state();
		$elsewhere = $this->messageIds($this->mailbox($this->own, 'Archive'))[0];
		$foreign = $this->messageIds($this->mailbox($this->account(MailActor::BOB), 'INBOX'))[0];
		foreach ([[$elsewhere, MailFlagBatchMessages::otherFolder()], [$foreign, MailMessages::messageNotFound()]] as [$id, $reason]) {
			$list = $this->list([1, 2]);
			$list['message_ids'][] = $id;
			foreach ([[], ['confirm' => true, 'plan_state' => 'none']] as $confirmation) {
				$reply = $this->call($list + $confirmation);
				if ($confirmation === [] || $id === $elsewhere) {
					$this->assertTrue($reply->isError(), $reply->describe());
					$this->assertStringContainsString('message_ids[2]', $reply->text());
					$this->assertStringContainsString($reason, $reply->text());
				}
				$this->assertArrayNotHasKey('batch', $reply->structured());
				$this->assertStringNotContainsString('Archive', $reply->text());
			}
		}
		$this->assertSame($before, $this->imap->state());
	}

	/** @return void without the right to read mail no subject, sender or address leaves, in the plan and in the receipt */
	public function testWithoutTheRightToReadOnlyIdsAreShown(): void {
		Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', 'read', false);
		$list = $this->list([1, 2]);
		$plan = $this->call($list);
		$receipt = $this->call($list + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		$this->assertSame(2, $receipt->structured()['batch']['applied'], $receipt->describe());
		foreach ([$plan, $receipt] as $reply) {
			$all = $reply->text() . json_encode($reply->structured(), JSON_THROW_ON_ERROR);
			foreach (['List 1', 'Carol', 'example.com', self::FOLDER] as $private) {
				$this->assertStringNotContainsString($private, $all);
			}
			$this->assertStringContainsString((string)$this->ids[1], $all);
		}
	}

	/** @return void one, twenty and thirty messages fit the time of one call */
	public function testAListFitsTheTimeOfOneCall(): void {
		foreach ([1, 20, 30] as $count) {
			$this->clear();
			$list = $this->list(range(1, $count), ['seen' => true]);
			$started = hrtime(true);
			$plan = $this->plan($list);
			$planned = (hrtime(true) - $started) / 1e9;
			$started = hrtime(true);
			$receipt = $this->confirmed($list, $plan);
			$seconds = (hrtime(true) - $started) / 1e9;
			self::markCell(sprintf('LT-5 %d messages over HTTP: plan %.2f s, confirmation %.2f s, %d changed', $count, $planned, $seconds, count($receipt['changed'])));
			$this->assertCount($count, $receipt['changed'], json_encode($receipt));
			$this->assertLessThan(BatchClock::WINDOW - BatchClock::RESERVE, $seconds);
		}
	}

	/** @param list<int> $numbers subjects read on the server, and no other @param ?list<int> $known the same in the Mail cache; null = equal */
	private function assertMarked(array $numbers, ?array $known = null): void {
		$uids = array_map('intval', explode(',', $this->uids($numbers)));
		$server = array_keys(array_filter($this->imap->state()[self::FOLDER]['flags'], static fn (array $flags): bool => in_array('\\Seen', $flags, true)));
		$this->assertSame($uids, $server, 'on the server');
		$cache = array_map(static fn (array $row): int => (int)$row['uid'], array_filter($this->select('mail_messages', 'mailbox_id', $this->mailbox($this->own, self::FOLDER), 'uid'),
			static fn (array $row): bool => (bool)$row['flag_seen']));
		$this->assertSame(array_map('intval', explode(',', $this->uids($known ?? $numbers))), array_values($cache), 'in the Mail app');
	}

	/** @param list<int> $numbers subjects @return string their UID set */
	private function uids(array $numbers): string {
		return implode(',', array_map(fn (int $number): string => (string)$this->select('mail_messages', 'id', $this->ids[$number], 'id')[0]['uid'], $numbers));
	}

	/** @param list<int> $numbers subjects @param array<string, bool> $flags asked state @return array<string, mixed> the arguments */
	private function list(array $numbers, array $flags = ['seen' => true]): array {
		return ['message_ids' => array_map(fn (int $number): int => $this->ids[$number], $numbers)] + $flags;
	}

	/** @param array<string, mixed> $list arguments @return array<string, mixed> its plan */
	private function plan(array $list): array {
		$reply = $this->call($list);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertTrue($reply->structured()['requiresConfirmation'] ?? false, $reply->describe());
		return $reply->structured();
	}

	/** @param array<string, mixed> $list arguments @param array<string, mixed> $plan the approved plan @return array<string, mixed> its receipt */
	private function confirmed(array $list, array $plan): array {
		$reply = $this->call($list + ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertArrayHasKey('batch', $reply->structured(), $reply->describe());
		return $reply->structured();
	}

	/** @param array<string, mixed> $arguments call @return \OCA\Mcp\Tests\Integration\Support\ToolReply its answer */
	private function call(array $arguments): \OCA\Mcp\Tests\Integration\Support\ToolReply {
		return (new McpClient(self::$credential ??= LoginFactory::basic(MailActor::ALICE)))->tool(self::TOOL, $arguments);
	}

	/** @return void no message of the folder has a flag; Mail does not always notice a flag another client removed, so its rows are cleared too */
	private function clear(): void {
		$this->imap->store(self::FOLDER, '1:*', '-FLAGS.SILENT (\\Seen \\Flagged)');
		$this->sync();
		$query = $this->official()->getQueryBuilder();
		$query->update('mail_messages')
			->set('flag_seen', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->set('flag_flagged', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($query->expr()->eq('mailbox_id', $query->createNamedParameter($this->mailbox($this->own, self::FOLDER), IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	/** @return void the Mail app reads the folder again */
	private function sync(): void {
		MailActor::run(MailActor::ALICE, 'sync-drafts', ['accountId' => $this->own, 'folder' => self::FOLDER]);
	}
}
