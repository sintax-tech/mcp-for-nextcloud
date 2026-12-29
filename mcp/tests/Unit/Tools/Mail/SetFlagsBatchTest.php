<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mail\Events\MessageFlaggedEvent;
use OCA\Mcp\Access\Grants\{GrantPolicy, RenewedAdmission};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanChanged, PlanRenderer, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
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
		$this->assertSame([], $this->app->imapCommands(), 'the plan never contacts the server');
		$this->assertSame('Mark 20 emails as read', $plan['effect']);
		$this->assertSame($ids, array_column($plan['items'], 'messageId'));
		$this->assertSame(range(0, 19), array_column($plan['items'], 'index'));

		$receipt = $this->confirm(['message_ids' => $ids, 'seen' => true]);
		$this->assertSame(['total' => 20, 'applied' => 20, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame(range(0, 19), $receipt['changed']);
		$one = ['imap:fetch:envelope,flags', 'imap:store:+\\seen', 'imap:fetch:envelope,flags'];
		$this->assertSame(['imap:status', 'imap:select', 'imap:status(selected)', ...array_merge(...array_fill(0, 20, $one)), 'imap:logout'], $this->app->imapCommands());
		foreach ($ids as $id) {
			$this->assertSame(['\\seen'], $this->app->messages[$id]['serverFlags']);
		}
		$this->assertSame($ids, array_map(static fn (object $event): int => $event->message->getId(), $this->events));
		$this->assertCount(20, $this->asked, 'the policy is read again before each message');
		$this->assertSame(['alice', 'mail', 'flags'], array_slice($this->asked[0], 0, 3));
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
		$this->assertReplanned(['message_ids' => [1, 2], 'seen' => true, 'plan_state' => $state]);
		$this->assertSame([], $this->app->imapCommands());
	}

	/** @return iterable<string, array{string, string}> where the message is missing or another one, and the reason given */
	public static function gone(): iterable {
		yield 'from the cache' => ['cache', MailMessages::messageNotFound()];
		yield 'from the server' => ['server', MailMessages::messageNotFound()];
		yield 'from the server, with an empty entry of Horde' => ['empty', MailMessages::messageNotFound()];
		yield 'replaced on the server' => ['replaced', MailMessages::messageChanged()];
	}

	/** @param string $where what happened to it @param string $reason why it fails @return void it fails alone and the others are marked */
	#[DataProvider('gone')]
	public function testAMessageGoneAfterThePlanFailsAlone(string $where, string $reason): void {
		$call = $this->approved(['message_ids' => [1, 2, 3], 'seen' => true]);
		match ($where) {
			'cache' => (function (): void { unset($this->app->messages[2]); })(),
			'server' => $this->app->messages[2]['onServer'] = false,
			'empty' => $this->app->messages[2]['serverMessageId'] = '',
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

	/** @return void a change stored but not read back is uncertain, and one flag held of two as well */
	public function testAChangeThatCannotBeReadBackIsUncertain(): void {
		$fetches = 0;
		$this->app->onFetch = static function () use (&$fetches): void {
			if (++$fetches === 2) { throw new \RuntimeException('lost'); }
		};
		$receipt = $this->confirm(['message_ids' => [1, 2], 'seen' => true]);
		$this->assertSame([1, 1], [$receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);

		$this->app->onFetch = null;
		$this->app->onStore = static fn (int $uid, string $flag): bool => $flag !== '+\\flagged';
		$receipt = $this->confirm(['message_ids' => [3, 4], 'seen' => true, 'flagged' => true]);
		$this->assertSame([1, 1], [$receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
	}

	/** @return void a connection lost before the change of a message leaves that message not attempted: nothing was sent for it */
	public function testAConnectionCutBeforeAChangeStopsTheList(): void {
		$this->app->onFetch = static fn (int $uid): bool => $uid !== 2 ? true : throw new \RuntimeException('lost');
		$receipt = $this->confirm(['message_ids' => [1, 2, 3], 'seen' => true]);
		$this->assertSame([1, 0, 2], [$receipt['batch']['applied'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
		$this->assertSame(MailFlagBatchMessages::serverFailed(), $receipt['stopped']);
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
		$this->assertSame(3, count(array_keys($this->app->imapCommands(), 'imap:logout', true)));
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

	/** @return void a policy that cannot be read never lets a message through, at the start or midway */
	public function testAnUnreadablePolicyStopsTheList(): void {
		$call = $this->approved(['message_ids' => [1, 2], 'seen' => true]);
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

	/** @return void only a receipt of this tool gets the extra rows */
	public function testTheReceiptCardSaysWhatWasAlreadySo(): void {
		$this->app->withMessage(1, ['id' => 2, 'seen' => true]);
		$rows = MailFlagBatchPlanRenderer::receipt($this->confirm(['message_ids' => [1, 2], 'seen' => true]));
		$this->assertSame('1 changed, 1 already as asked', $rows[0]['text']);
		$this->assertSame([], MailFlagBatchPlanRenderer::receipt(['messageId' => 7, 'changed' => []]));
	}

	/** @param array<string, mixed> $call confirmed call @return void it answers a new plan and changes nothing */
	private function assertReplanned(array $call): void {
		try {
			$this->handler()->handle($call, 'alice');
			$this->fail('accepted');
		} catch (PlanChanged $changed) {
			$this->assertSame(MailFlagBatchMessages::planChanged(), $changed->plan['warnings'][0]['message']);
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

	private function preview(): SetFlagsBatchPreview {
		return new SetFlagsBatchPreview($this->context());
	}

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
