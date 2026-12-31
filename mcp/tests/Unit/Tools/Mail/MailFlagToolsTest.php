<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mail\Events\MessageFlaggedEvent;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailFlagMessages, MailFlagPlanRenderer};
use OCA\Mcp\Modules\Mail\Editing\MailFlagTools;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageFlaggedEvent.php';

/**
 * mail_set_flags against a Mail app in memory: the plan reads the flags on the server, on a read-only selection, and shows
 * what the user may read; a confirmed call needs the plan's state, re-resolves the message and, on one client, checks the
 * generation before and after the read-write selection, the message and its state on the server before it stores only the
 * asked flags that differ, then tells the Mail app of each change. Another user's message, another generation, a changed
 * plan or state, a state the server does not tell and a failing server never change a flag.
 */
final class MailFlagToolsTest extends TestCase {
	/** What a plan asks the server: nothing that changes it. */
	private const READ = ['imap:status', 'imap:examine', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:logout'];
	/** What a confirmed call that answers with a new plan asks the server. */
	private const REPLANNED = ['imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:logout'];

	/** The app in memory. */
	private FakeMailMessageApp $app;

	/** The grants of alice. */
	private GrantPolicy $policy;

	/** @var list<object> events dispatched */
	private array $events = [];

	/**
	 * Alice owns account 11 with INBOX (1); bob owns account 22 with INBOX (9). Message 7 of alice is unread and not
	 * flagged.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->app = (new FakeMailMessageApp())
			->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withAccount(22, 'bob', 'Bob', 'bob@example.com');
		$this->app->flagEvent = MessageFlaggedEvent::class;
		$this->app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(22, ['id' => 9, 'name' => 'INBOX']);
		$this->app->withMessage(1, ['id' => 7, 'subject' => 'Budget review']);
		$this->policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
	}

	/**
	 * Without confirm the plan reads the state with one FETCH of a read-only selection, names the message and the change, and carries its
	 * state; what identifies the message is shown as far as alice may read it.
	 *
	 * @return void
	 */
	public function testThePlanReadsTheServerAndShowsOnlyWhatAliceMayRead(): void {
		$this->policy->setGrant('alice', 'mail', 'read', true);
		$plan = $this->tools()->preview('mail_set_flags', ['message_id' => 7, 'seen' => true, 'flagged' => false], 'alice');
		$this->assertSame(self::READ, $this->app->imapCommands());
		$this->assertSame([false], $this->app->cachedClients);
		$this->assertSame(['messageId' => 7, 'accountId' => 11, 'mailboxId' => 1, 'account' => 'alice@example.com', 'folder' => 'INBOX'], array_intersect_key($plan['target'], array_flip(['messageId', 'accountId', 'mailboxId', 'account', 'folder'])));
		$this->assertSame([['flag' => 'seen', 'from' => MailFlagMessages::state('seen', false), 'to' => MailFlagMessages::state('seen', true)]], $plan['changes']);
		$this->assertSame([['flag' => 'flagged', 'state' => MailFlagMessages::state('flagged', false)]], $plan['unchanged']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plan[PlanState::ARGUMENT]);

		$plan = $this->tools()->preview('mail_set_flags', ['message_id' => 7, 'seen' => true], 'alice');
		$this->assertSame('Budget review', $plan['target']['subject']);
		$this->assertSame(MailMessages::UNTRUSTED_NOTICE, $plan['notice']);

		$this->policy->setGrant('alice', 'mail', 'read', false);
		$this->assertSame(['messageId' => 7, 'accountId' => 11, 'mailboxId' => 1], $this->tools()->preview('mail_set_flags', ['message_id' => 7, 'seen' => true], 'alice')['target']);
	}

	/**
	 * The confirmed call checks the generation, selects read-write, checks the generation of the selection and the
	 * message, stores only the flag that differs on that same client, tells the Mail app, and the server holds it.
	 *
	 * @return void
	 */
	public function testAConfirmedCallStoresOnlyTheAskedChangeOnTheCheckedSelection(): void {
		$out = $this->confirm(['message_id' => 7, 'seen' => true, 'flagged' => false]);
		$this->assertSame([...self::READ, 'imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:fetch:envelope,flags', 'imap:store:+\\seen', 'imap:logout'], $this->app->imapCommands());
		$this->assertSame(['\\seen'], $this->app->messages[7]['serverFlags']);
		$this->assertSame(['messageId' => 7, 'changed' => [['flag' => 'seen', 'to' => MailFlagMessages::state('seen', true)]], 'flags' => ['seen' => true, 'flagged' => false]], $out);
		$this->assertCount(1, $this->events);
		$this->assertSame(['seen', true, 7], [$this->events[0]->flag, $this->events[0]->set, $this->events[0]->message->getId()]);
	}

	/**
	 * A flag already as asked is not stored and no event is sent; the answer says nothing changed.
	 *
	 * @return void
	 */
	public function testAFlagAlreadyAsAskedIsLeftAsItIs(): void {
		$this->app->withMessage(1, ['id' => 8, 'seen' => true]);
		$out = $this->confirm(['message_id' => 8, 'seen' => true]);
		$this->assertNotContains('imap:store:+\\seen', $this->app->imapCommands());
		$this->assertSame([], $out['changed']);
		$this->assertSame([MailFlagMessages::alreadySet()], $out['notes']);
		$this->assertSame([], $this->events);
	}

	/**
	 * Clearing removes exactly that flag and keeps the others.
	 *
	 * @return void
	 */
	public function testClearingRemovesOnlyThatFlag(): void {
		$this->app->withMessage(1, ['id' => 9, 'seen' => true, 'flagged' => true, 'serverFlags' => ['\\seen', '\\flagged', '\\answered']]);
		$this->confirm(['message_id' => 9, 'flagged' => false]);
		$this->assertSame(['\\seen', '\\answered'], $this->app->messages[9]['serverFlags']);
		$this->assertContains('imap:store:-\\flagged', $this->app->imapCommands());
	}

	/**
	 * Without plan_state, or with the state of another plan, nothing is changed: the first is an argument error,
	 * the second the new plan with its warning, from one connection.
	 *
	 * @return void
	 */
	public function testAConfirmedCallNeedsTheStateOfItsPlan(): void {
		try {
			$this->tools()->call('mail_set_flags', ['message_id' => 7, 'seen' => true, 'confirm' => true], 'alice');
			$this->fail('plan_state required');
		} catch (ArgumentValidationException) {
			$this->assertSame([], $this->app->imapCommands());
		}
		$other = $this->tools()->preview('mail_set_flags', ['message_id' => 7, 'flagged' => true], 'alice')[PlanState::ARGUMENT];
		$this->app->journal->exchangeArray([]);
		try {
			$this->tools()->call('mail_set_flags', ['message_id' => 7, 'seen' => true, 'confirm' => true, PlanState::ARGUMENT => $other], 'alice');
			$this->fail('new plan expected');
		} catch (PlanChanged $e) {
			$this->assertSame(MailFlagMessages::planChanged(), $e->plan['warnings'][0]['message']);
			$this->assertSame(self::REPLANNED, $this->app->imapCommands());
		}
	}

	/**
	 * When the Mail app resynchronizes the folder to another UID generation between the plan and the confirmation, the
	 * plan state of the old one no longer matches: the answer is the new plan and nothing is changed.
	 *
	 * @return void
	 */
	public function testAPlanOfAnotherGenerationIsNotConfirmed(): void {
		$state = $this->tools()->preview('mail_set_flags', ['message_id' => 7, 'seen' => true], 'alice')[PlanState::ARGUMENT];
		$token = FakeMailMessageApp::syncToken('9');
		$this->app->folders[1] = ['newToken' => $token, 'changedToken' => $token, 'vanishedToken' => $token] + $this->app->folders[1];
		$this->app->uidValidity['INBOX'] = '9';
		$this->app->journal->exchangeArray([]);
		try {
			$this->tools()->call('mail_set_flags', ['message_id' => 7, 'seen' => true, 'confirm' => true, PlanState::ARGUMENT => $state], 'alice');
			$this->fail('new plan expected');
		} catch (PlanChanged) {
			$this->assertSame(self::REPLANNED, $this->app->imapCommands());
			$this->assertSame([], $this->app->messages[7]['serverFlags']);
		}
	}

	/**
	 * A cache of another UID generation is refused before the selection; a folder recreated before the selection is
	 * refused after it, before any STORE; a different Message-ID too.
	 *
	 * @return void
	 */
	public function testAnotherGenerationNeverChangesAFlag(): void {
		$this->app->withFolder(11, ['id' => 2, 'name' => 'Regenerated'])->withFolder(11, ['id' => 3, 'name' => 'Racing']);
		$this->app->withMessage(2, ['id' => 21])->withMessage(3, ['id' => 31])->withMessage(1, ['id' => 6]);
		$states = array_map(fn (int $id): string => $this->state(['message_id' => $id, 'seen' => true]), [21 => 21, 31 => 31, 6 => 6]);
		$this->app->uidValidity['Regenerated'] = '8';
		$this->app->uidValidityOnOpen['Racing'] = '8';
		$this->app->messages[6]['serverMessageId'] = '<other@example.com>';
		$expected = [21 => [['imap:status', 'imap:logout'], ['imap:status', 'imap:logout']],
			31 => [['imap:status', 'imap:examine', 'imap:status(selected)', 'imap:logout'], ['imap:status', 'imap:select', 'imap:status(selected)', 'imap:logout']],
			6 => [self::READ, self::REPLANNED]];
		foreach ($expected as $id => [$planned, $confirmed]) {
			$this->app->journal->exchangeArray([]);
			$this->assertSame(MailMessages::messageChanged(), $this->failure(['message_id' => $id, 'seen' => true]), 'the plan');
			$this->assertSame($planned, $this->app->imapCommands());
			$this->app->journal->exchangeArray([]);
			$this->assertSame(MailMessages::messageChanged(), $this->failure(['message_id' => $id, 'seen' => true, PlanState::ARGUMENT => $states[$id]]));
			$this->assertSame($confirmed, $this->app->imapCommands());
		}
		$this->assertSame([], array_values(array_filter($this->app->imapCommands(), static fn (string $c): bool => str_starts_with($c, 'imap:store'))));
		$this->assertSame([], $this->events);
	}

	/**
	 * A folder the server opens only for reading is refused before any STORE, with its reason; the client has no cache of
	 * its own, whose empty entry would make a message that is gone look unread.
	 *
	 * @return void
	 */
	public function testAReadOnlyFolderIsRefusedBeforeTheChange(): void {
		$this->app->openMode = 1;
		$this->assertSame(MailFlagMessages::readOnly(), $this->failure(['message_id' => 7, 'seen' => true]));
		$this->assertSame([...self::READ, 'imap:status', 'imap:select', 'imap:status(selected)', 'imap:logout'], $this->app->imapCommands());
		$this->assertSame([], $this->app->messages[7]['serverFlags']);
		$this->assertSame([], $this->events);
		$this->assertSame([false, false], $this->app->cachedClients);
	}

	/** @return iterable<string, array{list<string>, list<string>, bool, bool}> server flags at the plan and after it, and whether the first and the new plan change the message */
	public static function drifts(): iterable {
		yield 'read by another client after the plan' => [[], ['\\seen'], true, false];
		yield 'marked unread by another client after the plan' => [['\\seen'], [], false, true];
	}

	/**
	 * The Mail cache never learns what the other client did: only the server knows, in both plans.
	 *
	 * @param list<string> $before flags at the plan @param list<string> $after flags at the confirmation
	 * @param bool $planned whether the approved plan changes the message @param bool $replanned whether the new one does
	 * @return void nothing is written, one connection finds the change and plans again, and that plan can be approved
	 */
	#[DataProvider('drifts')]
	public function testAMessageChangedByAnotherClientNeedsANewPlan(array $before, array $after, bool $planned, bool $replanned): void {
		$call = ['message_id' => 7, 'seen' => true];
		$this->app->messages[7]['serverFlags'] = $before;
		$plan = $this->tools()->preview('mail_set_flags', $call, 'alice');
		$this->assertSame($planned, $plan['changes'] !== []);
		$this->app->messages[7]['serverFlags'] = $after;
		$this->app->journal->exchangeArray([]);
		$this->app->cachedClients = [];
		$new = $this->replanned($call + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]);
		$this->assertSame(self::REPLANNED, $this->app->imapCommands());
		$this->assertSame([false], $this->app->cachedClients);
		$this->assertSame($replanned, $new['changes'] !== []);
		$this->assertSame([MailFlagMessages::planChanged()], array_column($new['warnings'], 'message'));
		$this->tools()->call('mail_set_flags', $call + ['confirm' => true, PlanState::ARGUMENT => $new[PlanState::ARGUMENT]], 'alice');
		$this->assertSame(['\\seen'], $this->app->messages[7]['serverFlags']);
	}

	/** @return iterable<string, array{list<string>, list<string>, list<string|null>}> server flags at the first reading and at the second one, and the current state of each flag the new plan changes */
	public static function lateDrifts(): iterable {
		yield 'one of two flags set by another client' => [[], ['\\seen'], [MailFlagMessages::state('flagged', false)]];
		yield 'a flag already so cleared by another client' => [['\\seen'], [], [MailFlagMessages::state('seen', false), MailFlagMessages::state('flagged', false)]];
		yield 'both flags set by another client' => [[], ['\\seen', '\\flagged'], []];
	}

	/**
	 * @param list<string> $before flags at the plan and the first reading @param list<string> $after flags at the second one
	 * @param list<string|null> $from current states the new plan changes
	 * @return void a change that only the reading right before the STORE shows needs a new plan too: nothing is written, on one connection
	 */
	#[DataProvider('lateDrifts')]
	public function testAChangeBetweenTheReadingsNeedsANewPlan(array $before, array $after, array $from): void {
		$call = ['message_id' => 7, 'seen' => true, 'flagged' => true];
		$this->app->messages[7]['serverFlags'] = $before;
		$state = $this->state($call);
		$readings = 0;
		$this->app->onFetch = function () use (&$readings, $after): void {
			if (++$readings === 2) { $this->app->messages[7]['serverFlags'] = $after; }
		};
		$this->app->journal->exchangeArray([]);
		$this->app->cachedClients = [];
		$new = $this->replanned($call + [PlanState::ARGUMENT => $state]);
		$this->assertSame(['imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope,flags', 'imap:fetch:envelope,flags', 'imap:logout'], $this->app->imapCommands());
		$this->assertSame([false], $this->app->cachedClients);
		$this->assertSame([$after, []], [$this->app->messages[7]['serverFlags'], $this->events]);
		$this->assertSame([MailFlagMessages::planChanged()], array_column($new['warnings'], 'message'));
		$this->assertSame($from, array_column($new['changes'], 'from'));
		$this->app->onFetch = null;
		$this->tools()->call('mail_set_flags', $call + ['confirm' => true, PlanState::ARGUMENT => $new[PlanState::ARGUMENT]], 'alice');
		$this->assertEqualsCanonicalizing(['\\seen', '\\flagged'], $this->app->messages[7]['serverFlags']);
	}

	/** @return void a flag nobody asked for can change without undoing the approval */
	public function testAFlagNotAskedForIsNotCompared(): void {
		$state = $this->state(['message_id' => 7, 'seen' => true]);
		$this->app->messages[7]['serverFlags'] = ['\\flagged'];
		$this->tools()->call('mail_set_flags', ['message_id' => 7, 'seen' => true, 'confirm' => true, PlanState::ARGUMENT => $state], 'alice');
		$this->assertSame(['\\flagged', '\\seen'], $this->app->messages[7]['serverFlags']);
	}

	/** @return iterable<string, array{\Closure(FakeMailMessageApp): void, bool}> how the server does not tell the state, and whether the selection survives */
	public static function silences(): iterable {
		yield 'no selection' => [static function (FakeMailMessageApp $app): void { $app->selectFails = true; }, false];
		yield 'connection lost, hidden by Horde' => [static function (FakeMailMessageApp $app): void { $app->onFetch = static fn (): bool => false; }, false];
		yield 'FETCH refused, message found' => [static function (FakeMailMessageApp $app): void { $app->onFetch = static fn (): string => 'refused'; }, true];
		yield 'FETCH and SEARCH refused' => [static function (FakeMailMessageApp $app): void {
			$app->onFetch = static fn (): string => 'refused';
			$app->onSearch = static fn () => throw new \RuntimeException('NO [UNAVAILABLE] secret');
		}, true];
		yield 'FETCH refused, connection lost at the SEARCH' => [static function (FakeMailMessageApp $app): void {
			$app->onFetch = static fn (): string => 'refused';
			$app->onSearch = static fn (): bool => false;
		}, false];
		yield 'no flags in the answer' => [static function (FakeMailMessageApp $app): void { $app->omittedItems = [\Horde_Imap_Client::FETCH_FLAGS]; }, true];
	}

	/** @param \Closure(FakeMailMessageApp): void $silence how @param bool $selected whether the selection survives @return void the plan says the state is unknown, a confirmation writes nothing, and the message is never called missing */
	#[DataProvider('silences')]
	public function testAStateTheServerDoesNotTellIsUnknown(\Closure $silence, bool $selected): void {
		$call = ['message_id' => 7, 'seen' => true];
		$known = $this->state($call);
		$silence($this->app);
		$plan = $this->tools()->preview('mail_set_flags', $call, 'alice');
		$this->assertSame([null], array_column($plan['changes'], 'from'));
		$this->assertSame([MailFlagMessages::stateUnknown()], array_column($plan['warnings'], 'message'));
		$this->assertStringContainsString(MailFlagBatchMessages::unknown() . ' → ', (string)(new MailFlagPlanRenderer())->render($plan));
		foreach ([$known, $plan[PlanState::ARGUMENT]] as $state) {
			$this->assertSame($selected ? MailFlagMessages::unread() : MailFlagMessages::unavailable(), $this->failure($call + [PlanState::ARGUMENT => $state]));
		}
		$this->app->selectFails = false;
		$this->app->onFetch = $this->app->onSearch = null;
		$this->app->omittedItems = [];
		$this->assertSame([MailFlagMessages::state('seen', false)], array_column($this->replanned($call + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]])['changes'], 'from'));
		$this->assertSame([[], []], [$this->app->messages[7]['serverFlags'], $this->events]);
		$this->assertNotContains('imap:reconnect', $this->app->imapCommands());
	}

	/** @return void a message is missing only once a UID SEARCH does not find it, in the plan and in the confirmation */
	public function testAMissingMessageIsProved(): void {
		$state = $this->state(['message_id' => 7, 'seen' => true]);
		$this->app->messages[7]['onServer'] = false;
		foreach ([[], [PlanState::ARGUMENT => $state]] as $confirmed) {
			$this->app->journal->exchangeArray([]);
			$this->assertSame(MailMessages::messageNotFound(), $this->failure(['message_id' => 7, 'seen' => true] + $confirmed));
			$this->assertSame(['imap:fetch:envelope,flags', 'imap:uidsearch', 'imap:logout'], array_slice($this->app->imapCommands(), 3));
		}
	}

	/**
	 * Another user's message and a missing one answer the same, without any IMAP command, in plan and confirm alike.
	 *
	 * @return void
	 */
	public function testForeignAndMissingMessagesAreIndistinguishable(): void {
		$this->app->withMessage(9, ['id' => 900]);
		foreach ([900, 12345] as $id) {
			try {
				$this->tools()->preview('mail_set_flags', ['message_id' => $id, 'seen' => true], 'alice');
				$this->fail('not found expected');
			} catch (ToolFailure $e) {
				$this->assertSame(MailMessages::messageNotFound(), $e->getMessage());
			}
			$this->assertSame(MailMessages::messageNotFound(), $this->failure(['message_id' => $id, 'seen' => true, PlanState::ARGUMENT => str_repeat('a', 64)]));
		}
		$this->assertSame([], $this->app->imapCommands());
	}

	/**
	 * A failing STORE gives a fixed message, never the server's text, logs out and sends no event.
	 *
	 * @return void
	 */
	public function testAServerFailureHidesItsDetails(): void {
		$this->app->storeFails = true;
		$failure = $this->failure(['message_id' => 7, 'seen' => true]);
		$this->assertSame(MailFlagMessages::unavailable(), $failure);
		$this->assertStringNotContainsString('secret', $failure);
		$this->assertSame('imap:logout', array_slice($this->app->imapCommands(), -1)[0]);
		$this->assertSame([], $this->events);
	}

	/** @param array<string, mixed> $arguments arguments without confirm @return string the state of their plan */
	private function state(array $arguments): string {
		return $this->tools()->preview('mail_set_flags', $arguments, 'alice')[PlanState::ARGUMENT];
	}

	/** @param array<string, mixed> $arguments arguments and state of a plan @return array<string, mixed> the new plan the confirmed call answers with */
	private function replanned(array $arguments): array {
		try {
			$this->tools()->call('mail_set_flags', $arguments + ['confirm' => true], 'alice');
		} catch (PlanChanged $e) {
			return $e->plan;
		}
		$this->fail('new plan expected');
	}

	/**
	 * The confirmed answer, after a plan for the same arguments.
	 *
	 * @param array<string, mixed> $arguments arguments without confirm
	 * @return array<string, mixed> the decoded answer
	 */
	private function confirm(array $arguments): array {
		$state = $this->tools()->preview('mail_set_flags', $arguments, 'alice')[PlanState::ARGUMENT];
		$result = $this->tools()->call('mail_set_flags', $arguments + ['confirm' => true, PlanState::ARGUMENT => $state], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * The message of a failing confirmed call, after a plan for the same arguments when none is given.
	 *
	 * @param array<string, mixed> $arguments arguments without confirm
	 * @return string the failure message
	 */
	private function failure(array $arguments): string {
		try {
			$state = $arguments[PlanState::ARGUMENT] ?? $this->tools()->preview('mail_set_flags', $arguments, 'alice')[PlanState::ARGUMENT];
			$this->tools()->call('mail_set_flags', ['confirm' => true, PlanState::ARGUMENT => $state] + $arguments, 'alice');
		} catch (ToolFailure $e) {
			return $e->getMessage();
		}
		$this->fail('mail_set_flags did not fail');
	}

	/**
	 * The flag tool over the app in memory.
	 *
	 * @return MailFlagTools the tool
	 */
	private function tools(): MailFlagTools {
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturn('UTC');
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$events = $this->createStub(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$this->events[] = $event;
		});
		return new MailFlagTools($this->app, new MailGateway($this->app), new MailMessageGateway($this->app), new UserTimezone($config), FakeMailLinks::create($this),
			new PlanState($config), $this->policy, $events);
	}
}
