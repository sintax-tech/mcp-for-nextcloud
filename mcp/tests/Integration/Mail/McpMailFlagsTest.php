<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Modules\Mail\Presentation\MailFlagMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCP\Server;
use PHPUnit\Framework\Attributes\{DataProvider, Group};

/**
 * mail_set_flags against the real Mail app and a real IMAP server (Mail cells only; mail/seed-flags.sh seeds the
 * Flags folder).
 *
 * Without `mail.flags` the tool is absent and uncallable. With it alone: a plan changes nothing on the server; a
 * confirmed call sets exactly the asked flag of exactly that message (every other folder, message and flag on the server
 * stays as it was) and the Mail cache follows; a flag already as asked changes nothing; a plan_state of another plan or of
 * another state on the server, a state the server does not tell, a cached UID of an older generation and another user's
 * message never change a flag.
 */
#[Group('mail')]
final class McpMailFlagsTest extends IntegrationTestCase {
	use MailCellRows;

	/** The flag tool. */
	private const TOOL = 'mail_set_flags';

	/**
	 * Runs only in a Mail cell.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Mail cell only (MCP_IT_WITH_MAIL=1)');
		}
	}

	/**
	 * Leaves alice without the flags and messages grants, as the other Mail tests expect.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant(MailActor::ALICE, 'mail', 'flags', false);
			$policy->setGrant(MailActor::ALICE, 'mail', 'read', false);
		}
		parent::tearDown();
	}

	/**
	 * With the messages grant but not the flags one, the tool is neither listed nor callable.
	 *
	 * @return void
	 */
	public function testWithoutTheGrantTheToolIsAbsent(): void {
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(MailActor::ALICE, 'mail', 'read', true);
		$policy->setGrant(MailActor::ALICE, 'mail', 'flags', false);
		$this->assertNotContains(self::TOOL, array_column(MailActor::run(MailActor::ALICE, 'tools'), 'name'));
		$target = $this->subjects($this->mailbox($this->account(MailActor::ALICE), 'Flags'))['Flag target'];
		$calls = MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[self::TOOL, ['message_id' => $target, 'seen' => true]]]]);
		$this->assertSame(['refused' => true], $calls[0]['result']);
	}

	/**
	 * With the flags grant alone, a plan changes nothing; confirmed calls change exactly the asked flag and the cache
	 * follows; already-set flags, a foreign plan state, an older generation and another user's message change nothing.
	 *
	 * @return void
	 */
	public function testConfirmedCallsChangeExactlyTheAskedFlags(): void {
		Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', 'flags', true);
		$own = $this->account(MailActor::ALICE);
		$folder = $this->mailbox($own, 'Flags');
		$bySubject = $this->subjects($folder);
		$uid = fn (int $id): int => (int)$this->select('mail_messages', 'id', $id, 'id')[0]['uid'];
		$foreign = $this->messageIds($this->mailbox($this->account(MailActor::BOB), 'INBOX'))[0];
		$regen = $this->subjects($this->mailbox($own, 'Regen'))['Regen original'];
		$imap = $this->imap();
		$before = $imap->state();

		self::markCell('ml5-flags-start');
		$plan = $this->call([self::TOOL, ['message_id' => $bySubject['Flag target'], 'seen' => true]]);
		$this->assertTrue($plan['structuredContent']['requiresConfirmation']);
		$this->assertArrayNotHasKey('subject', $plan['structuredContent']['target'], 'no subject without mail.read');
		$this->assertSame($before, $imap->state(), 'a plan changes nothing on the server');

		$this->confirm($plan, ['message_id' => $bySubject['Flag target'], 'seen' => true]);
		$expected = $before;
		$expected['Flags']['flags'][$uid($bySubject['Flag target'])] = ['\\Seen'];
		$this->assertSameExceptModseq($expected, $imap->state(), 'only \\Seen of the target changed');
		$this->assertSame(1, (int)$this->select('mail_messages', 'id', $bySubject['Flag target'], 'id')[0]['flag_seen'], 'the Mail cache follows');

		$both = [self::TOOL, ['message_id' => $bySubject['Flag both'], 'flagged' => false]];
		$this->confirm($this->call($both), $both[1]);
		$expected['Flags']['flags'][$uid($bySubject['Flag both'])] = ['\\Answered', '\\Seen'];
		$this->assertSameExceptModseq($expected, $imap->state(), 'only \\Flagged of the other message was removed');

		$current = $imap->state();
		$already = [self::TOOL, ['message_id' => $bySubject['Flag already read'], 'seen' => true]];
		$done = $this->confirm($this->call($already), $already[1]);
		$this->assertSame([], json_decode($done['content'][0]['text'], true)['changed']);
		$this->assertSame($current, $imap->state(), 'an already-set flag changes nothing, not even a modification sequence');

		$other = $this->call([self::TOOL, ['message_id' => $bySubject['Flag target HTTP'], 'flagged' => true]]);
		$wrong = $this->call([self::TOOL, ['message_id' => $bySubject['Flag target HTTP'], 'seen' => true, 'confirm' => true, PlanState::ARGUMENT => $other['structuredContent'][PlanState::ARGUMENT]]]);
		$this->assertSame(MailFlagMessages::planChanged(), $wrong['structuredContent']['warnings'][0]['message'], 'the plan of other arguments confirms nothing');

		foreach ([[], ['confirm' => true, PlanState::ARGUMENT => $other['structuredContent'][PlanState::ARGUMENT]]] as $confirmation) {
			$refused = $this->call([self::TOOL, ['message_id' => $regen, 'seen' => true] + $confirmation]);
			$this->assertSame(['content' => [['type' => 'text', 'text' => MailMessages::messageChanged()]], 'isError' => true], $refused, 'never on a UID of another generation');
		}
		$missing = $this->call([self::TOOL, ['message_id' => $foreign, 'seen' => true]]);
		$this->assertSame(['content' => [['type' => 'text', 'text' => MailMessages::messageNotFound()]], 'isError' => true], $missing, 'another user\'s message reads like a missing one');
		self::markCell('ml5-flags-end');
		$this->assertSame($current, $imap->state(), 'the refused calls changed nothing');
		$imap->close();
	}

	/** @return iterable<string, array{bool, bool}> whether the message was read at the plan, and at the confirmation */
	public static function drifts(): iterable {
		yield 'marked read by another client' => [false, true];
		yield 'marked unread by another client' => [true, false];
	}

	/**
	 * The Mail app is not synchronized after the other client's change, so only the server can tell.
	 *
	 * @param bool $before whether the message is read at the plan @param bool $after whether it is at the confirmation
	 * @return void nothing is stored, and the new plan, from the same connection, shows the state of now and can be approved
	 */
	#[DataProvider('drifts')]
	public function testAMessageMarkedAfterThePlanNeedsANewPlan(bool $before, bool $after): void {
		[$own, $id, $uid, $imap] = $this->listed();
		$mark = static fn (bool $read) => $imap->store('Flag list', (string)$uid, ($read ? '+' : '-') . 'FLAGS.SILENT (\\Seen)');
		$arguments = ['message_id' => $id, 'seen' => true];
		try {
			$mark($before);
			$plan = $this->call([self::TOOL, $arguments]);
			$this->assertSame($before, $plan['structuredContent']['changes'] === [], json_encode($plan, JSON_THROW_ON_ERROR));
			$mark($after);
			$state = $imap->state();
			$proxy = new ImapProxy($own);
			try {
				$new = $this->call([self::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]]);
				$this->assertSame([1, 0], [$proxy->count('connect'), $proxy->count('store')]);
			} finally {
				$proxy->close();
			}
			$this->assertSame(MailFlagMessages::planChanged(), $new['structuredContent']['warnings'][0]['message'] ?? '', json_encode($new, JSON_THROW_ON_ERROR));
			$this->assertSame($after, $new['structuredContent']['changes'] === []);
			$this->assertSame($state, $imap->state());
			$this->confirm($new, $arguments);
			$this->assertSame(['\\Seen'], $imap->state()['Flag list']['flags'][$uid]);
		} finally {
			$mark(false);
			$imap->close();
		}
	}

	/**
	 * Another client changes the message between the two readings of the confirmation, right before the STORE.
	 *
	 * @param bool $before whether the message is read at the plan and the first reading @param bool $after whether it is at the second one
	 * @return void nothing is stored, and the new plan comes from the same connection
	 */
	#[DataProvider('drifts')]
	public function testAMessageMarkedRightBeforeTheChangeNeedsANewPlan(bool $before, bool $after): void {
		[$own, $id, $uid, $imap] = $this->listed();
		$item = static fn (bool $read): string => ($read ? '+' : '-') . 'FLAGS.SILENT (\\Seen)';
		$arguments = ['message_id' => $id, 'seen' => true, 'flagged' => true];
		try {
			$imap->store('Flag list', (string)$uid, $item($before));
			$plan = $this->call([self::TOOL, $arguments]);
			$this->assertCount($before ? 1 : 2, $plan['structuredContent']['changes'], json_encode($plan, JSON_THROW_ON_ERROR));
			$proxy = new ImapProxy($own, change: [2, 'Flag list', $uid, $item($after)]);
			try {
				$new = $this->call([self::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]]);
				$this->assertSame([1, 0, 1], [$proxy->count('connect'), $proxy->count('store'), $proxy->count('changed')], json_encode($new, JSON_THROW_ON_ERROR));
			} finally {
				$proxy->close();
			}
			$this->assertSame(MailFlagMessages::planChanged(), $new['structuredContent']['warnings'][0]['message'] ?? '', json_encode($new, JSON_THROW_ON_ERROR));
			$this->assertCount($after ? 1 : 2, $new['structuredContent']['changes']);
			$this->assertSame($after ? ['\\Seen'] : [], $imap->state()['Flag list']['flags'][$uid]);
			$this->confirm($new, $arguments);
			$this->assertSame(['\\Flagged', '\\Seen'], $imap->state()['Flag list']['flags'][$uid]);
		} finally {
			$imap->store('Flag list', (string)$uid, '-FLAGS.SILENT (\\Seen \\Flagged)');
			$imap->close();
		}
	}

	/** @return void a FETCH the server refuses with the connection alive is no missing message: the plan does not know the state, and the confirmation writes nothing */
	public function testARefusedFetchIsNotAMissingMessage(): void {
		[$own, $id, $uid, $imap] = $this->listed();
		$arguments = ['message_id' => $id, 'seen' => true];
		$state = $this->call([self::TOOL, $arguments])['structuredContent'][PlanState::ARGUMENT];
		$proxy = new ImapProxy($own, refuse: [1, 2]);
		try {
			$plan = $this->call([self::TOOL, $arguments])['structuredContent'];
			$this->assertSame([MailFlagMessages::stateUnknown()], array_column($plan['warnings'] ?? [], 'message'));
			$this->assertNull($plan['changes'][0]['from']);
			$refused = $this->call([self::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $state]]);
			$this->assertSame(['content' => [['type' => 'text', 'text' => MailFlagMessages::unread()]], 'isError' => true], $refused);
			$this->assertSame([2, 0, 2], [$proxy->count('connect'), $proxy->count('store'), $proxy->count('refused')]);
			$this->assertSame([], $imap->state()['Flag list']['flags'][$uid]);
		} finally {
			$proxy->close();
			$imap->close();
		}
	}

	/** @return array{int, int, int, ImapProbe} with the flags grant: alice's account, a message of "Flag list" without flags, its UID and an open probe */
	private function listed(): array {
		Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', 'flags', true);
		$own = $this->account(MailActor::ALICE);
		$id = $this->subjects($this->mailbox($own, 'Flag list'))['List 1'];
		$uid = (int)$this->select('mail_messages', 'id', $id, 'id')[0]['uid'];
		$imap = $this->imap();
		$imap->store('Flag list', (string)$uid, '-FLAGS.SILENT (\\Seen \\Flagged)');
		return [$own, $id, $uid, $imap];
	}

	/**
	 * Asserts two server states are equal but for the highest modification sequences, which any STORE moves.
	 *
	 * @param array<string, array<string, mixed>> $expected expected state
	 * @param array<string, array<string, mixed>> $actual state read now
	 * @param string $message what is checked
	 * @return void
	 */
	private function assertSameExceptModseq(array $expected, array $actual, string $message): void {
		$strip = static fn (array $state): array => array_map(static fn (array $folder): array => array_diff_key($folder, ['highestmodseq' => 0]), $state);
		$this->assertSame($strip($expected), $strip($actual), $message);
		foreach ($expected as $name => $folder) {
			if ($name !== 'Flags') {
				$this->assertSame($folder['highestmodseq'] ?? null, $actual[$name]['highestmodseq'] ?? null, "$name untouched");
			}
		}
	}

	/**
	 * One call as alice through the real registry.
	 *
	 * @param array{0:string, 1:array<string, mixed>} $call tool and arguments
	 * @return array<string, mixed> the MCP result
	 */
	private function call(array $call): array {
		return MailActor::run(MailActor::ALICE, 'calls', ['calls' => [$call]])[0]['result'];
	}

	/**
	 * The confirmed call of a plan.
	 *
	 * @param array<string, mixed> $plan the MCP result of the plan
	 * @param array<string, mixed> $arguments the arguments of the plan
	 * @return array<string, mixed> the MCP result of the confirmed call
	 */
	private function confirm(array $plan, array $arguments): array {
		$result = $this->call([self::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT]]]);
		$this->assertArrayNotHasKey('isError', $result, json_encode($result, JSON_THROW_ON_ERROR));
		return $result;
	}
}
