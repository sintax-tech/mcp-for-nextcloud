<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mail\Events\MessageFlaggedEvent;
use OCA\Mcp\Access\Grants\{GrantPolicy, RenewedAdmission};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Activity\{WriteOutcome, WriteOutcomeReader};
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanChanged, PlanRenderer, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Editing\{FlagMessageContext, SetFlagsBatchHandler, SetFlagsBatchPreview};
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway};
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailFlagBatchPlanRenderer, MailFlagMessages, MailMessages};
use OCA\Mcp\Modules\Mail\Tools\SetFlagsBatch;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailLinks, FakeMailMessageApp, MailMessageToolsRegistryTest};
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageFlaggedEvent.php';

/**
 * mail_set_flags_batch against a Mail app in memory: one plan and one confirmation for a list of one folder, the whole
 * list refused before any change, one IMAP client per call, a message that is gone failing alone, and anything about the
 * folder, the server, the access or an unconfirmed change ending the call with an exact receipt.
 */
final class SetFlagsBatchTest extends TestCase {
	use ReadsWriteOutcome;

	private FakeMailMessageApp $app;
	private GrantPolicy $policy;
	/** @var list<object> events dispatched */
	private array $events = [];
	/** Whether the dispatcher of the Mail event fails. */
	private bool $eventFails = false;
	/** @var bool|\Throwable what the MCP policy answers now, or throws */
	private bool|\Throwable $admits = true;
	/** @var list<list<mixed>> what the policy was asked before each message */
	private array $asked = [];
	/** Seconds on the clock of the batch. */
	private float $now = 0.0;
	/** @var list<array<mixed>> context of each log line */
	private array $logged = [];

	/** @return void alice owns account 11 with INBOX (messages 1 to 30) and Archive (40), and account 12; bob owns 22 */
	protected function setUp(): void {
		$this->app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withAccount(12, 'alice', 'Home', 'home@example.com')->withAccount(22, 'bob', 'Bob', 'bob@example.com');
		$this->app->flagEvent = MessageFlaggedEvent::class;
		$this->app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(11, ['id' => 2, 'name' => 'Private archive'])
			->withFolder(12, ['id' => 3, 'name' => 'INBOX'])->withFolder(22, ['id' => 9, 'name' => 'INBOX']);
		foreach (range(1, 30) as $id) {
			$this->app->withMessage(1, ['id' => $id]);
		}
		$this->app->withMessage(2, ['id' => 40])->withMessage(3, ['id' => 41])->withMessage(9, ['id' => 90]);
		$this->policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$this->policy->setGrant('alice', 'mail', 'read', true);
	}

	/** @return void the tool needs the grant of the single one, its capability and these arguments */
	public function testTheToolUsesTheExistingFlagsGrant(): void {
		$definition = SetFlagsBatch::definition();
		$this->assertSame([$definition->name => $definition->operation], LegacyCatalogContract::MAIL_TOOLS_1_8_0);
		$this->assertSame(['mail.flags_batch'], $definition->requires);
		$properties = (array)$definition->toArray()['inputSchema']['properties'];
		$this->assertSame(['message_ids', 'seen', 'flagged', 'plan_state'], array_keys($properties));
	}

	/** @return void two calls, one confirmation, one client; every message checked and read back on that selection */
	public function testTwentyMessagesTakeOnePlanOneConfirmationAndOneClient(): void {
		$ids = array_reverse(range(1, 20));
		$plan = $this->preview()->plan(['message_ids' => $ids, 'seen' => true], 'alice');
		$read = ['imap:status', 'imap:examine', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:logout'];
		$this->assertSame($read, $this->app->imapCommands(), 'one read-only connection, one FETCH');
		$this->assertSame('Mark 20 emails as read', $plan['effect']);
		$this->assertSame($ids, array_column($plan['items'], 'messageId'));
		$this->assertSame(range(0, 19), array_column($plan['items'], 'index'));

		$call = $this->approved(['message_ids' => $ids, 'seen' => true]);
		$this->app->journal->exchangeArray([]);
		$receipt = $this->runs($call);
		$this->assertSame(['total' => 20, 'applied' => 20, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame(range(0, 19), $receipt['changed']);
		$one = ['imap:fetch:envelope,flags', 'imap:store:+\\seen', 'imap:fetch:envelope,flags'];
		$this->assertSame(['imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope,flags', ...array_merge(...array_fill(0, 20, $one)), 'imap:logout'], $this->app->imapCommands());
		foreach ($ids as $id) {
			$this->assertSame(['\\seen'], $this->app->messages[$id]['serverFlags']);
		}
		$this->assertSame($ids, array_map(static fn (object $event): int => $event->message->getId(), $this->events));
		$this->assertSame([...array_fill(0, 21, 'flags'), 'read'], array_column($this->asked, 2), 'the policy is read again before the server is asked, before each message, and before the receipt names them');
		$this->assertSame(['alice', 'mail'], array_slice($this->asked[0], 0, 2));
		$this->assertSame([false, false, false], $this->app->cachedClients, 'one client a call, never the Horde cache');
	}

	/** @return void a message already as asked counts as applied, says so and is not stored */
	public function testAMessageAlreadyAsAskedIsLeftAsItIs(): void {
		$this->app->withMessage(1, ['id' => 2, 'seen' => true]);
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame(3, $receipt['batch']['applied']);
		$this->assertSame([[0, 2], [1]], [$receipt['changed'], $receipt['already_set']]);
		$this->assertTrue($receipt['applied'][1]['already_set']);
		$this->assertSame('2 changed, 1 already as asked', $receipt['marked']);
		$this->assertCount(2, $this->events);
		$this->assertCount(2, array_filter($this->app->imapCommands(), static fn (string $command): bool => str_starts_with($command, 'imap:store')));
	}

	/** @return void repeating an approved call changes nothing more */
	public function testRepeatingIsSafe(): void {
		$list = ['message_ids' => [1, 2], 'seen' => true, 'flagged' => false];
		$this->confirm($list);
		$again = $this->confirm($list);
		$this->assertSame([[], [0, 1]], [$again['changed'], $again['already_set']]);
		$this->assertCount(2, $this->events);
	}

	/** @return void both flags in one call, each stored only where it differs */
	public function testBothFlagsChangeTogether(): void {
		$this->app->withMessage(1, ['id' => 2, 'flagged' => true, 'serverFlags' => ['\\flagged', '\\answered']]);
		$plan = $this->preview()->plan(['message_ids' => [1, 2], 'seen' => true, 'flagged' => false], 'alice');
		$this->assertSame('Mark 2 emails as read · Remove the flag from 2 emails', $plan['effect']);
		$this->confirm(['message_ids' => [1, 2], 'seen' => true, 'flagged' => false]);
		$this->assertSame([['\\seen'], ['\\answered', '\\seen']], [$this->app->messages[1]['serverFlags'], $this->app->messages[2]['serverFlags']]);
	}

	/** @return iterable<string, array{array<string, mixed>, string}> malformed calls and the argument named */
	public static function malformed(): iterable {
		yield 'no list' => [['seen' => true], 'message_ids'];
		yield 'empty' => [['message_ids' => [], 'seen' => true], 'message_ids'];
		yield 'too many' => [['message_ids' => range(1, BatchPlan::MAX_ITEMS + 1), 'seen' => true], 'message_ids'];
		yield 'not a list' => [['message_ids' => ['a' => 1], 'seen' => true], 'message_ids'];
		yield 'not a number' => [['message_ids' => [1, '2'], 'seen' => true], 'message_ids[1]'];
		yield 'zero' => [['message_ids' => [1, 2, 0], 'seen' => true], 'message_ids[2]'];
	}

	/** @param array<string, mixed> $arguments malformed @param string $path the argument named @return void */
	#[DataProvider('malformed')]
	public function testAMalformedListIsAnInvalidCall(array $arguments, string $path): void {
		foreach ([fn () => $this->preview()->plan($arguments, 'alice'), fn () => $this->handler()->handle($arguments + ['plan_state' => 'x'], 'alice')] as $call) {
			try {
				$call();
				$this->fail('accepted');
			} catch (ArgumentValidationException $e) {
				$this->assertStringContainsString($path, $e->getMessage());
			}
		}
		$this->assertStringContainsString('Split a longer list', MailFlagBatchMessages::idsRule());
		$this->assertSame([], $this->app->imapCommands());
	}

	/** @return void a list with neither seen nor flagged asks for nothing */
	public function testACallThatAsksForNoFlagIsRefused(): void {
		$this->expectException(ArgumentValidationException::class);
		$this->preview()->plan(['message_ids' => [1]], 'alice');
	}

	/** @return iterable<string, array{list<int>, int, string}> refused lists: ids, the zero-based item named, its reason */
	public static function refused(): iterable {
		yield 'repeated' => [[1, 2, 1], 2, BatchMessages::repeated(0)];
		yield 'another folder' => [[1, 40], 1, MailFlagBatchMessages::otherFolder()];
		yield 'another account' => [[1, 2, 41], 2, MailFlagBatchMessages::otherFolder()];
		yield 'not found' => [[1, 77], 1, MailMessages::messageNotFound()];
		yield 'of somebody else' => [[1, 90], 1, MailMessages::messageNotFound()];
	}

	/** @param list<int> $ids refused list @param int $index item named @param string $reason why @return void nothing is changed and no other folder is named */
	#[DataProvider('refused')]
	public function testOneBadMessageRefusesTheList(array $ids, int $index, string $reason): void {
		try {
			$this->preview()->plan(['message_ids' => $ids, 'seen' => true], 'alice');
			$this->fail('accepted');
		} catch (ToolFailure $e) {
			$this->assertSame(BatchMessages::refused('message_ids', $index, $reason), $e->getMessage());
			$this->assertStringNotContainsString('Private archive', $e->getMessage());
		}
		$this->assertSame([], $this->app->imapCommands());
	}

	/** @return void a message moved to another folder after the plan refuses the confirmed list before any change */
	public function testAMessageInAnotherFolderRefusesTheConfirmedList(): void {
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->app->journal->exchangeArray([]);
		$this->app->messages[2]['mailboxId'] = 2;
		$this->assertStringContainsString(MailFlagBatchMessages::otherFolder(), $this->refusal($call));
		$this->assertSame([], $this->app->imapCommands());
	}

	/** @return void the approval binds the order, the ids, the flags and the generation of the folder */
	public function testAnotherListNeedsAnotherApproval(): void {
		$state = $this->preview()->plan(['message_ids' => [1, 2], 'seen' => true], 'alice')['plan_state'];
		foreach ([['message_ids' => [2, 1], 'seen' => true], ['message_ids' => [1], 'seen' => true], ['message_ids' => [1, 2], 'seen' => false],
			['message_ids' => [1, 2], 'seen' => true, 'flagged' => true]] as $other) {
			$this->assertReplanned($other + ['plan_state' => $state]);
		}
		$token = FakeMailMessageApp::syncToken('8');
		$this->app->folders[1] = ['newToken' => $token, 'changedToken' => $token, 'vanishedToken' => $token] + $this->app->folders[1];
		$this->app->uidValidity['INBOX'] = '8';
		$this->assertReplanned(['message_ids' => [1, 2], 'seen' => true, 'plan_state' => $state]);
		$this->assertNothingStored();
	}

	/** @return iterable<string, array{string, string}> where the message is missing or another one, and the reason given */
	public static function gone(): iterable {
		yield 'from the cache' => ['cache', MailMessages::messageNotFound()];
		yield 'from the server' => ['server', MailMessages::messageNotFound()];
		yield 'replaced on the server' => ['replaced', MailMessages::messageChanged()];
		yield 'replaced by one without a Message-ID' => ['anonymous', MailMessages::messageChanged()];
	}

	/** @param string $where what happened to it @param string $reason why it fails @return void it fails alone and the others are marked */
	#[DataProvider('gone')]
	public function testAMessageGoneAfterThePlanFailsAlone(string $where, string $reason): void {
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		match ($where) {
			'cache' => (function (): void { unset($this->app->messages[2]); })(),
			'server' => $this->app->messages[2]['onServer'] = false,
			'anonymous' => $this->app->messages[2]['serverMessageId'] = '',
			'replaced' => $this->app->messages[2]['serverMessageId'] = '<other@example.com>',
		};
		$receipt = $this->runs($call);
		$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 1, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([1, $reason], [$receipt['failed'][0]['index'], $receipt['failed'][0]['reason']]);
		$this->assertArrayNotHasKey('stopped', $receipt);
		$this->assertSame(['\\seen'], $this->app->messages[3]['serverFlags']);
	}

	/** @return void a message the server leaves as it was fails alone, and the Mail app is not told of a change */
	public function testAMessageTheServerKeepsAsItWasFailsAlone(): void {
		$this->app->onStore = static fn (int $uid): bool => $uid !== 2;
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame([2, 1], [$receipt['batch']['applied'], $receipt['batch']['failed']]);
		$this->assertStringContainsString(MailFlagBatchMessages::kept(), json_encode($receipt['failed'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		$this->assertCount(2, $this->events);
	}

	/** @return void a change the server did not confirm ends the call: that message uncertain, the next ones untouched */
	public function testAConnectionCutDuringAChangeStopsTheList(): void {
		$this->app->onStore = static fn (int $uid): bool => $uid < 3 ? true : throw new \RuntimeException('IMAP said: secret mailbox detail');
		$receipt = $this->confirm(['message_ids' => [1, 2, 3, 4, 5], 'seen' => true]);
		$this->assertSame(['total' => 5, 'applied' => 2, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 2], $receipt['batch']);
		$this->assertSame([3, 4], array_column($receipt['not_attempted'], 'index'));
		$this->assertSame(MailFlagBatchMessages::stoppedUncertain(), $receipt['stopped']);
		$this->assertStringNotContainsString('secret', json_encode($receipt, JSON_THROW_ON_ERROR));
		$this->assertSame('imap:logout', $this->app->imapCommands()[array_key_last($this->app->imapCommands())]);
	}

	/** @return void with the first message uncertain nothing is applied, and the receipt still says something may be written */
	public function testAnUncertainFirstMessageIsNotReadAsNothingChanged(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->storeFails = true;
		$receipt = self::incompleteAnswer(fn (): array => $this->runs($call));
		$this->assertSame([0, 1, 1], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertTrue($receipt['partial']);
	}

	/** @return void a change stored but not read back is uncertain and stops the list */
	public function testAChangeThatCannotBeReadBackIsUncertain(): void {
		$fetches = 0;
		$this->app->onFetch = static function (int $uid, int $asked) use (&$fetches): void {
			if ($asked === 1 && ++$fetches === 2) { throw new \RuntimeException('lost'); }
		};
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true]);
		$this->assertSame([1, 1], [$receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
	}

	/** @return void one flag held of two is no success: the receipt separates what is confirmed from what differs, and no further message starts */
	public function testAFlagHeldOfTwoIsNotApplied(): void {
		$this->app->onStore = static fn (int $uid, string $flag): bool => $uid !== 3 || $flag !== '+\\flagged';
		$receipt = $this->confirm(['message_ids' => [1, 3, 4], 'seen' => true, 'flagged' => true]);
		$this->assertSame([1, 1, 1], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagBatchMessages::diverged(['seen' => true], ['flagged' => true]), $receipt['uncertain'][0]['reason']);
		$this->assertSame('Confirmed on the mail server: marked read. Not as asked: this message is now not flagged there. Another mail app may have changed it.', $receipt['uncertain'][0]['reason']);
		$this->assertSame([[0], true, 2], [$receipt['changed'], $receipt['partial'], $receipt['not_attempted'][0]['index']]);
		$this->assertSame(MailFlagBatchMessages::stoppedUncertain(), $receipt['stopped']);
		$this->assertSame([], $this->app->messages[4]['serverFlags']);
	}

	/** @return void a flag that was already so and another client undid meanwhile: the message is not counted as applied */
	public function testAFlagUndoneByAnotherClientIsNotApplied(): void {
		$this->app->withMessage(1, ['id' => 2, 'seen' => true]);
		$this->app->onStore = function (int $uid): bool {
			if ($uid === 2) { $this->app->messages[2]['serverFlags'] = []; }
			return true;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true, 'flagged' => true]);
		$this->assertSame([1, 1], [$receipt['batch']['applied'], $receipt['batch']['uncertain']]);
		$this->assertSame(MailFlagBatchMessages::diverged(['flagged' => true], ['seen' => true]), $receipt['uncertain'][0]['reason']);
		$this->assertSame(['seen', 'flagged', 'flagged'], array_map(static fn (object $event): string => $event->flag, $this->events), 'the Mail app is told only of what is confirmed');
	}

	/** @return void a folder the server opened only for reading gets no STORE, at the start or once it turns read-only midway */
	public function testAReadOnlyFolderIsNeverStored(): void {
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->app->journal->exchangeArray([]);
		$this->app->openMode = 1;
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagMessages::readOnly()), $this->refusal($call));
		$this->assertSame(['imap:status', 'imap:select', 'imap:status(selected)', 'imap:logout'], $this->app->imapCommands());
		$this->app->openMode = 2;
		$this->app->onFetch = function (int $uid, int $asked): void { $this->app->openMode = $asked === 1 && $uid === 2 ? 1 : 2; };
		$receipt = $this->runs($call);
		$this->assertSame([1, 0, 2], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagMessages::readOnly(), $receipt['stopped']);
		$this->assertSame([], $this->app->messages[2]['serverFlags']);
	}

	/** @return void an answer without the flags is no proof that a message was already unread, and nothing is written for it */
	public function testAnAnswerWithoutFlagsIsNotAnAnswer(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => false]);
		$this->app->omittedItems = [\Horde_Imap_Client::FETCH_FLAGS];
		$receipt = $this->runs($call);
		$this->assertSame(WriteOutcome::Nothing, (new WriteOutcomeReader())->result(ToolResult::json($receipt)));
		$this->assertSame([0, 2], [$receipt['batch']['applied'], $receipt['batch']['uncertain']]);
		$this->assertSame([MailFlagMessages::unread(), MailFlagMessages::unread()], array_column($receipt['uncertain'], 'reason'));
		$this->assertArrayNotHasKey('partial', $receipt, 'nothing was sent to change a message');
		$this->assertNothingStored();
	}

	/** @return iterable<string, array{\Closure(FakeMailMessageApp): void}> how the server tells nothing of message 2 with the selection alive */
	public static function refusals(): iterable {
		yield 'FETCH refused, message found' => [static function (FakeMailMessageApp $app): void {}];
		yield 'FETCH and SEARCH refused' => [static function (FakeMailMessageApp $app): void { $app->onSearch = static fn () => throw new \RuntimeException('NO [UNAVAILABLE] secret'); }];
	}

	/** @param \Closure(FakeMailMessageApp): void $search what the UID SEARCH answers @return void a refused FETCH is no missing message: the plan says so of that message alone */
	#[DataProvider('refusals')]
	public function testARefusedFetchIsPlannedAsUnknown(\Closure $search): void {
		$this->app->onFetch = static fn (int $uid): mixed => $uid === 2 ? 'refused' : null;
		$search($this->app);
		$plan = $this->preview()->plan(['message_ids' => [1, 2, 3], 'seen' => true], 'alice');
		$this->assertSame([MailFlagMessages::state('seen', false), null, MailFlagMessages::state('seen', false)], array_map(static fn (array $item): ?string => $item['changes'][0]['from'], $plan['items']));
		$this->assertContains(MailFlagBatchMessages::stateUnknown(), $plan['notes']);
		$this->assertStringNotContainsString('secret', json_encode($plan, JSON_THROW_ON_ERROR));
		$this->assertSame(1, count(array_keys($this->app->imapCommands(), 'imap:uidsearch', true)), 'one search for all of them');
		$call = ['message_ids' => [1, 2, 3], 'seen' => true, 'plan_state' => $plan['plan_state']];
		$receipt = $this->runs($call);
		$this->assertSame([2, 1], [$receipt['batch']['applied'], $receipt['batch']['uncertain']], 'still refused: the others are marked');
		$this->assertSame([], $this->app->messages[2]['serverFlags']);
	}

	/**
	 * @param \Closure(FakeMailMessageApp): void $search what the UID SEARCH answers
	 * @return void that message is uncertain alone, never gone, without a STORE; the list goes on, whether the server refused it in the first reading or right before its change
	 */
	#[DataProvider('refusals')]
	public function testARefusedFetchLeavesOneMessageUncertain(\Closure $search): void {
		foreach ([3, 1] as $asked) {
			$this->setUp();
			$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
			$search($this->app);
			$this->app->onFetch = static fn (int $uid, int $together): mixed => $uid === 2 && $together === $asked ? 'refused' : null;
			$receipt = $this->runs($call);
			$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 0], $receipt['batch']);
			$this->assertSame([1, MailFlagMessages::unread()], [$receipt['uncertain'][0]['index'], $receipt['uncertain'][0]['reason']]);
			$this->assertArrayNotHasKey('stopped', $receipt);
			$this->assertSame([[], ['\\seen']], [$this->app->messages[2]['serverFlags'], $this->app->messages[3]['serverFlags']]);
			$this->assertStringNotContainsString('secret', json_encode($receipt, JSON_THROW_ON_ERROR));
		}
	}

	/** @return void a change stored whose reading back is refused is uncertain and stops the list, as one lost with the connection */
	public function testARefusedReadingBackStopsTheList(): void {
		$fetches = 0;
		$this->app->onFetch = static function (int $uid, int $asked) use (&$fetches): mixed {
			return $asked === 1 && ++$fetches === 2 ? 'refused' : null;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true]);
		$this->assertSame([1, 1, true], [$receipt['batch']['uncertain'], $receipt['batch']['not_attempted'], $receipt['partial']]);
	}

	/** @return void a connection lost at the search proves nothing and is not opened again: the plan is unknown, the confirmation refused */
	public function testAConnectionLostAtTheSearchProvesNothing(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->messages[2]['onServer'] = false;
		$this->app->onSearch = static fn (): bool => false;
		$this->assertContains(MailFlagBatchMessages::stateUnknown(), $this->preview()->plan(['message_ids' => [1, 2], 'seen' => true], 'alice')['notes']);
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::serverFailed()), $this->refusal($call));
		$this->assertNotContains('imap:reconnect', $this->app->imapCommands());
	}

	/** @return void a drift found while the state of another message is unknown: the new plan shows both, from the one reading */
	public function testANewPlanKeepsWhatIsUnknown(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->messages[1]['serverFlags'] = ['\\seen'];
		$this->app->onFetch = static fn (int $uid): mixed => $uid === 2 ? 'refused' : null;
		$new = $this->assertReplanned($call);
		$this->assertSame([[], [null]], array_map(static fn (array $item): array => array_column($item['changes'], 'from'), $new['items']));
		$this->assertContains(MailFlagBatchMessages::stateUnknown(), $new['notes']);
	}

	/** @return void a message without a Message-ID, for which Mail made one up, is still the one at its UID */
	public function testAMessageWithoutAMessageIdIsMarked(): void {
		$this->app->withMessage(1, ['id' => 2, 'messageId' => '<nextcloud-mail-generated.20261229.abc@cloud.example>', 'serverMessageId' => '']);
		$this->assertSame(2, $this->confirm(['message_ids' => [1, 2], 'seen' => true])['batch']['applied']);
	}

	/** @return iterable<string, array{list<string>, list<string>, bool, bool}> flags of message 2 on the server at the plan and after it, and whether the first and the new plan change it */
	public static function drifts(): iterable {
		yield 'read by another client after the plan' => [[], ['\\seen'], true, false];
		yield 'marked unread by another client after the plan' => [['\\seen'], [], false, true];
	}

	/**
	 * The Mail cache never learns what the other client did: only the server knows, in both plans.
	 *
	 * @param list<string> $before flags at the plan @param list<string> $after flags at the confirmation
	 * @param bool $planned whether the approved plan changes message 2 @param bool $replanned whether the new one does
	 * @return void nothing is written, and the new plan shows the state of now and can be approved
	 */
	#[DataProvider('drifts')]
	public function testAMessageChangedByAnotherClientNeedsANewPlan(array $before, array $after, bool $planned, bool $replanned): void {
		$this->app->messages[2]['serverFlags'] = $before;
		$list = ['message_ids' => [1, 2, 3], 'seen' => true];
		$plan = $this->preview()->plan($list, 'alice');
		$this->assertSame($planned, $plan['items'][1]['changes'] !== []);
		$this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $plan['plan_state']);
		$this->app->messages[2]['serverFlags'] = $after;
		$this->app->journal->exchangeArray([]);
		$new = $this->assertReplanned($list + ['plan_state' => $plan['plan_state']]);
		$this->assertSame(['imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:logout'], $this->app->imapCommands(), 'the new plan comes from the reading that found the change');
		$this->assertSame($replanned, $new['items'][1]['changes'] !== []);
		$this->assertNotSame($plan['plan_state'], $new['plan_state']);
		$this->assertNothingStored();
		$this->assertSame(3, $this->runs($list + ['plan_state' => $new['plan_state']])['batch']['applied']);
	}

	/** @return void what the Mail cache thinks of a message never enters the plan nor its approval */
	public function testTheCacheIsNotTheState(): void {
		$this->app->withMessage(1, ['id' => 2, 'seen' => true, 'serverFlags' => []]);
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->messages[2]['seen'] = false;
		$this->assertSame([0, 1], $this->runs($call)['changed']);
	}

	/** @return void a message changed after the check of the list and before its own turn fails alone when its change was not approved */
	public function testAMessageChangedDuringTheListIsLeftAsItIs(): void {
		$this->app->messages[2]['serverFlags'] = ['\\seen'];
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->app->onStore = function (int $uid): bool {
			if ($uid === 1) { $this->app->messages[2]['serverFlags'] = []; }
			return true;
		};
		$receipt = $this->runs($call);
		$this->assertSame([2, 1], [$receipt['batch']['applied'], $receipt['batch']['failed']]);
		$this->assertSame([1, MailFlagMessages::drifted()], [$receipt['failed'][0]['index'], $receipt['failed'][0]['reason']]);
		$this->assertSame([], $this->app->messages[2]['serverFlags']);
	}

	/** @return void a state forged, cut or of a message that is gone since never lets a change through */
	public function testAForgedStateNeedsANewPlan(): void {
		$this->app->messages[2]['serverFlags'] = ['\\seen'];
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		$forged = $call;
		$forged['plan_state'][0] = '0';
		$this->assertReplanned($forged);
		$this->assertReplanned(['plan_state' => 'short'] + $call);
		$this->assertNotContains('imap:select', $this->app->imapCommands(), 'not even opened for writing');
		unset($this->app->messages[1]);
		$this->assertStringContainsString(MailMessages::messageNotFound(), $this->refusal($forged), 'no new plan can show a message that is gone');
		$this->assertNothingStored();
		$this->assertSame([2, 1], [$this->runs($call)['batch']['applied'], count($this->events)]);
	}

	/** @return iterable<string, array{\Closure(FakeMailMessageApp): void}> how the server does not answer a plan */
	public static function silences(): iterable {
		yield 'no selection' => [static function (FakeMailMessageApp $app): void { $app->selectFails = true; }];
		yield 'connection lost, hidden by Horde' => [static function (FakeMailMessageApp $app): void { $app->onFetch = static fn (): bool => false; }];
	}

	/** @param \Closure(FakeMailMessageApp): void $silence how @return void the plan says the state is unknown, and its approval only leads to a plan with the state */
	#[DataProvider('silences')]
	public function testAPlanWithoutTheServerSaysTheStateIsUnknown(\Closure $silence): void {
		$list = ['message_ids' => [1, 2], 'seen' => true];
		$silence($this->app);
		$plan = $this->preview()->plan($list, 'alice');
		$this->assertSame([[null], [null]], array_map(static fn (array $item): array => array_column($item['changes'], 'from'), $plan['items']));
		$this->assertContains(MailFlagBatchMessages::stateUnknown(), $plan['notes']);
		$this->assertStringContainsString(MailFlagBatchMessages::unknown() . ' → ', (string)(new MailFlagBatchPlanRenderer())->render($plan));
		$call = $list + ['plan_state' => $plan['plan_state']];
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::serverFailed()), $this->refusal($call), 'still silent');
		$this->app->selectFails = false;
		$this->app->onFetch = null;
		$known = $this->assertReplanned($call);
		$this->assertNotContains(MailFlagBatchMessages::stateUnknown(), $known['notes']);
		$this->assertNothingStored();
		$this->assertSame(2, $this->runs($list + ['plan_state' => $known['plan_state']])['batch']['applied']);
	}

	/** @return void a message the server no longer has, or a folder it recreated, cannot be planned */
	public function testAPlanNeedsEveryMessageOnTheServer(): void {
		$this->app->messages[2]['onServer'] = false;
		try {
			$this->preview()->plan(['message_ids' => [1, 2], 'seen' => true], 'alice');
			$this->fail('accepted');
		} catch (ToolFailure $e) {
			$this->assertSame(BatchMessages::refused('message_ids', 1, MailMessages::messageNotFound()), $e->getMessage());
		}
		$this->app->uidValidity['INBOX'] = '8';
		$this->expectExceptionMessage(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()));
		$this->preview()->plan(['message_ids' => [1], 'seen' => true], 'alice');
	}

	/** @return iterable<string, array{bool}> how Horde tells of a lost connection */
	public static function cuts(): iterable {
		yield 'by an exception' => [false];
		yield 'by an empty answer without a selection' => [true];
	}

	/** @return void the session lost while a change is read back: that message is uncertain, not gone, and nothing connects again */
	public function testAConnectionLostWhileReadingBackIsUncertain(): void {
		$fetches = 0;
		$this->app->onFetch = static function (int $uid, int $asked) use (&$fetches): bool {
			return $asked > 1 || $uid !== 2 || ++$fetches < 2;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame([1, 1, 1], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertNotContains('imap:reconnect', $this->app->imapCommands());
	}

	/**
	 * A connection lost before the change of a message leaves that message not attempted, not uncertain: only its FETCH was sent, so nothing can
	 * have been written for it, and calling it uncertain would send the person to check a message nobody touched.
	 *
	 * @param bool $swallowed whether Horde hides the failure: an empty answer instead of an exception
	 * @return void
	 */
	#[DataProvider('cuts')]
	public function testAConnectionCutBeforeAChangeStopsTheList(bool $swallowed): void {
		$this->app->onFetch = static fn (int $uid, int $asked): bool => $asked > 1 || $uid !== 2 ? true : ($swallowed ? false : throw new \RuntimeException('lost'));
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame([1, 0, 2], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagBatchMessages::serverFailed(), $receipt['stopped']);
		$this->assertStringContainsString('not_attempted', MailFlagBatchMessages::GUIDE_NOTE);
		$this->assertNotContains('imap:store:+\\seen', array_slice($this->app->imapCommands(), -2));
		$this->assertNotContains('imap:reconnect', $this->app->imapCommands());
	}

	/** @return void a server or folder that refuses at the start changes nothing and lists nothing */
	public function testAFailureBeforeTheFirstMessageIsARefusal(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->selectFails = true;
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::serverFailed()), $this->refusal($call));
		$this->app->selectFails = false;
		$this->app->uidValidityOnOpen['INBOX'] = '8';
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()), $this->refusal($call));
		$this->app->uidValidityOnOpen = [];
		$this->app->uidValidity['INBOX'] = '8';
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()), $this->refusal($call));
		$this->assertSame([], $this->app->messages[1]['serverFlags']);
		$this->assertSame(4, count(array_keys($this->app->imapCommands(), 'imap:logout', true)), 'the plan and the three confirmations');
	}

	/** @return void Mail resynchronizing the folder under another generation between two messages stops the list */
	public function testAFolderRecreatedMidwayStopsTheList(): void {
		$this->app->onStore = function (int $uid): bool {
			if ($uid === 2) {
				$token = FakeMailMessageApp::syncToken('8');
				$this->app->folders[1] = ['newToken' => $token, 'changedToken' => $token, 'vanishedToken' => $token] + $this->app->folders[1];
			}
			return true;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame([2, 1], [$receipt['batch']['applied'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagBatchMessages::folderChanged(), $receipt['stopped']);
	}

	/** @return void a folder Mail has not synchronized cannot be planned */
	public function testAFolderWithoutAGenerationIsRefused(): void {
		$this->app->folders[1] = ['newToken' => null, 'changedToken' => null, 'vanishedToken' => null] + $this->app->folders[1];
		$this->expectExceptionMessage(MailFlagBatchMessages::folderChanged());
		$this->preview()->plan(['message_ids' => [1], 'seen' => true], 'alice');
	}

	/** @return void access taken away between two messages stops the list and hides the subjects */
	public function testAccessRevokedMidwayStopsTheList(): void {
		$this->app->onStore = function (int $uid): bool {
			if ($uid === 2) { $this->admits = false; }
			return true;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2, 3, 4], 'seen' => true]);
		$this->assertSame([2, 2], [$receipt['batch']['applied'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagBatchMessages::accessChanged(), $receipt['stopped']);
		$this->assertStringNotContainsString('Subject', json_encode($receipt, JSON_THROW_ON_ERROR));
	}

	/** @return iterable<string, array{bool|\Throwable}> what the policy answers when the receipt is written */
	public static function hidden(): iterable {
		yield 'right or scope taken away' => [false];
		yield 'policy unreadable' => [new PolicyUnavailable('down')];
	}

	/** @param bool|\Throwable $answer policy during the last change @return void the last message is marked, and the receipt names positions and ids only */
	#[DataProvider('hidden')]
	public function testAccessLostDuringTheLastChangeHidesTheSubjects(bool|\Throwable $answer): void {
		$this->app->onStore = function (int $uid) use ($answer): bool {
			if ($uid === 2) { $this->admits = $answer; }
			return true;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true]);
		$this->assertSame(2, $receipt['batch']['applied']);
		$this->assertSame([[['index' => 0], ['index' => 1]], [1, 2]], [$receipt['applied'], $receipt['message_ids']]);
		$this->assertArrayNotHasKey('untrustedMailData', $receipt);
		$this->assertStringNotContainsString('Subject', json_encode($receipt, JSON_THROW_ON_ERROR));
	}

	/** @return void a policy that cannot be read never lets a message through, at the start or midway */
	public function testAnUnreadablePolicyStopsTheList(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
		$this->app->journal->exchangeArray([]);
		$this->admits = new PolicyUnavailable('down');
		$this->assertSame(MailFlagBatchMessages::refusal(MailFlagBatchMessages::policyUnavailable()), $this->refusal($call));
		$this->assertSame([], $this->app->imapCommands());
	}

	/** @return void no message starts with less than the reserve left */
	public function testNoMessageStartsWithoutTime(): void {
		$this->app->onStore = function (int $uid): bool {
			$this->now += 21.0;
			return true;
		};
		$receipt = $this->confirm(['message_ids' => [1, 2, 3, 4], 'seen' => true]);
		$this->assertSame([2, 2], [$receipt['batch']['applied'], $receipt['batch']['not_attempted']]);
		$this->assertSame(BatchMessages::timeUp(), $receipt['stopped']);
	}

	/** @return void a Mail app that cannot take the change into its cache is a note, not a failure */
	public function testACacheBehindIsANote(): void {
		$this->eventFails = true;
		$receipt = $this->confirm(['message_ids' => [1], 'seen' => true]);
		$this->assertSame(1, $receipt['batch']['applied']);
		$this->assertSame([MailFlagMessages::cacheBehind()], $receipt['notes']);
	}

	/** @return void an unexpected failure is told generically and logged without its message */
	public function testAnUnexpectedFailureKeepsItsMessageToItself(): void {
		$call = $this->approved(['message_ids' => [1], 'seen' => true]);
		$this->admits = new \LogicException('secret detail');
		$this->assertStringNotContainsString('secret', $this->refusal($call));
		$this->assertSame([['app' => 'mcp', 'exception_class' => \LogicException::class, 'code' => 0]], $this->logged);
	}

	/** @return void without the right to read, the plan and the receipt name ids and nothing else of a message */
	public function testWithoutTheRightToReadOnlyIdsAreShown(): void {
		$this->policy->setGrant('alice', 'mail', 'read', false);
		$plan = $this->preview()->plan(['message_ids' => [1, 2], 'seen' => true], 'alice');
		$this->assertSame(['accountId' => 11, 'mailboxId' => 1], $plan['target']);
		$this->assertArrayNotHasKey('notice', $plan);
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true]);
		$text = (new MailFlagBatchPlanRenderer())->render($plan) . json_encode([$plan, $receipt], JSON_THROW_ON_ERROR);
		foreach (['Subject', 'sender@example.com', 'INBOX', 'alice@example.com'] as $private) {
			$this->assertStringNotContainsString($private, $text);
		}
		$this->assertStringContainsString('`2`', $text);
	}

	/** @return void the text of the plan says, alone, what happens to each message */
	public function testThePlanTextShowsEveryMessageAndItsChange(): void {
		$this->app->withMessage(1, ['id' => 2, 'subject' => '', 'seen' => true])->withMessage(1, ['id' => 3, 'subject' => "**Pay** <b>now</b>\n# Title"]);
		$text = (string)(new MailFlagBatchPlanRenderer())->render($this->preview()->plan(['message_ids' => [1, 2, 3], 'seen' => true], 'alice'));
		$lines = explode("\n", $text);
		$this->assertStringStartsWith('**Mark 3 emails as read** · Folder: INBOX', $lines[0]);
		$this->assertStringContainsString('Subject 1', $lines[1]);
		$this->assertStringContainsString('sender@example.com', $lines[1]);
		$this->assertStringContainsString('→', $lines[1]);
		$this->assertStringContainsString('left as it is', $lines[2]);
		$this->assertStringNotContainsString('**Pay**', $text);
		$this->assertStringNotContainsString('<b>', $text);
		$this->assertStringContainsString(BatchMessages::notAtomic(), $text);
	}

	/** @return void the card shows every message whole or sends the answer to the chat, whose text cuts none */
	public function testTheCardShowsEveryMessageOrSendsTheAnswerToTheChat(): void {
		$module = MailMessageToolsRegistryTest::module($this, $this->app, '5.12.5', $this->policy);
		// 255 characters is what Mail stores of a subject.
		foreach ([['Short', false], [str_repeat('x', 255), false], [str_repeat('𝄞', 255), true]] as [$subject, $chat]) {
			$this->app->withMessage(1, ['id' => 1, 'subject' => $subject, 'from' => [[str_repeat('é', 100), 'sender@example.com']]]);
			$plan = $this->preview()->plan(['message_ids' => range(1, 30), 'seen' => true, 'flagged' => true], 'alice');
			$result = PlanRenderer::result($module, 'mail_set_flags_batch', $plan, true, false);
			$card = $result['structuredContent'][PlanCard::KEY];
			$this->assertSame($chat, $card['replyInChat'] ?? false, (string)strlen($subject));
			$this->assertSame(0, $card['omittedRows']);
			$this->assertStringContainsString($subject, $result['content'][0]['text']);
		}
	}

	/** @return void the button's answer quotes the first line, which names the messages: two lists of one folder never read the same */
	public function testTheFirstLineTellsTwoListsApart(): void {
		$module = MailMessageToolsRegistryTest::module($this, $this->app, '5.12.5', $this->policy);
		$lines = [];
		foreach ([[1, 2], [3, 4]] as $ids) {
			$plan = $this->preview()->plan(['message_ids' => $ids, 'seen' => true], 'alice');
			$row = PlanRenderer::result($module, 'mail_set_flags_batch', $plan, true, false)['structuredContent'][PlanCard::KEY]['rows'][0];
			$this->assertSame('target', $row['kind']);
			$this->assertStringContainsString('`' . implode(', ', $ids) . '`', $row['text']);
			$lines[] = $row['text'];
		}
		$this->assertNotSame($lines[0], $lines[1]);
	}

	/** @return void a subject, sender or folder the card cannot show exactly sends the answer to the chat */
	public function testAFlattenedValueSendsTheAnswerToTheChat(): void {
		$module = MailMessageToolsRegistryTest::module($this, $this->app, '5.12.5', $this->policy);
		$card = function () use ($module): array {
			$plan = $this->preview()->plan(['message_ids' => [1, 2], 'seen' => true], 'alice');
			return PlanRenderer::result($module, 'mail_set_flags_batch', $plan, true, false)['structuredContent'][PlanCard::KEY];
		};
		$this->app->withMessage(1, ['id' => 1, 'subject' => 'Order 7']);
		$this->assertArrayNotHasKey('replyInChat', $card());
		$this->app->withMessage(1, ['id' => 1, 'subject' => 'Order  7']);
		$this->assertTrue($card()['replyInChat']);
		$this->app->withMessage(1, ['id' => 1, 'subject' => 'Order 7', 'from' => [['Ann  Lee', 'sender@example.com']]]);
		$this->assertTrue($card()['replyInChat']);
		$this->app->withMessage(1, ['id' => 1, 'subject' => 'Order 7']);
		$this->app->folders[1]['name'] = 'IN  BOX';
		$this->assertTrue($card()['replyInChat']);
		$this->assertStringNotContainsString("\x03", json_encode($card(), JSON_THROW_ON_ERROR));
	}

	/** @return void only a receipt of this tool gets the extra rows */
	public function testTheReceiptCardSaysWhatWasAlreadySo(): void {
		$this->app->withMessage(1, ['id' => 2, 'seen' => true]);
		$rows = MailFlagBatchPlanRenderer::receipt($this->confirm(['message_ids' => [1, 2], 'seen' => true]));
		$this->assertSame('1 changed, 1 already as asked', $rows[0]['text']);
		$this->assertSame([], MailFlagBatchPlanRenderer::receipt(['messageId' => 7, 'changed' => []]));
	}

	/** @return void no STORE was sent */
	private function assertNothingStored(): void {
		$this->assertSame([], array_filter($this->app->imapCommands(), static fn (string $command): bool => str_starts_with($command, 'imap:store')));
	}

	/** @param array<string, mixed> $call confirmed call @return array<string, mixed> the new plan it answers with */
	private function assertReplanned(array $call): array {
		$clients = count($this->app->cachedClients);
		try {
			$this->handler()->handle($call, 'alice');
			$this->fail('accepted');
		} catch (PlanChanged $changed) {
			$this->assertSame(MailFlagBatchMessages::planChanged(), $changed->plan['warnings'][0]['message']);
			$this->assertCount($clients + 1, $this->app->cachedClients, 'one connection a call');
			return $changed->plan;
		}
	}

	/** @param array<string, mixed> $call confirmed call @return string the refusal */
	private function refusal(array $call): string {
		try {
			$this->handler()->handle($call, 'alice');
		} catch (ToolFailure $e) {
			return $e->getMessage();
		}
		$this->fail('accepted');
	}

	/** @param array<string, mixed> $arguments list and flags @return array<string, mixed> the call of an approved plan */
	private function approved(array $arguments): array {
		return $arguments + [PlanState::ARGUMENT => $this->preview()->plan($arguments, 'alice')[PlanState::ARGUMENT], 'confirm' => true];
	}

	/** @param array<string, mixed> $arguments list and flags @return array<string, mixed> receipt of the approved call */
	private function confirm(array $arguments): array {
		return $this->runs($this->approved($arguments));
	}

	/** @param array<string, mixed> $call confirmed call @return array<string, mixed> its receipt, the same as text and structured */
	private function runs(array $call): array {
		$result = $this->handler()->handle($call, 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertEquals($receipt, json_decode(json_encode($result['structuredContent'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
		return $receipt;
	}

	/** @return SetFlagsBatchPreview the plan side of the tool */
	private function preview(): SetFlagsBatchPreview {
		return new SetFlagsBatchPreview($this->context());
	}

	/** @return SetFlagsBatchHandler the confirmed side, with the policy, clock and logger of the test */
	private function handler(): SetFlagsBatchHandler {
		$admission = $this->createStub(RenewedAdmission::class);
		$admission->method('admits')->willReturnCallback(function (mixed ...$question): bool {
			$this->asked[] = $question;
			return $this->admits instanceof \Throwable ? throw $this->admits : $this->admits;
		});
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context): void { $this->logged[] = $context; });
		return new SetFlagsBatchHandler($this->context(), $admission, new BatchClock(fn (): float => $this->now, 0), $logger);
	}

	/** @return FlagMessageContext collaborators over the Mail app in memory */
	private function context(): FlagMessageContext {
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturn('UTC');
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$events = $this->createStub(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$this->eventFails ? throw new \RuntimeException('listener') : $this->events[] = $event;
		});
		return new FlagMessageContext($this->app, new MailGateway($this->app), new MailMessageGateway($this->app), new UserTimezone($config),
			FakeMailLinks::create($this), new PlanState($config), $this->policy, $events);
	}
}
