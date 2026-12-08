<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, ScopedMailGateway, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeSearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Account-scoped boundaries narrow native ownership and stop before querying a hidden mailbox's messages or IMAP. */
final class ScopedMailGatewaysTest extends TestCase {
	/** Synthetic native app, recording all reads and writes. */
	private FakeMailMessageApp $app;
	/** Raw account reader used to assemble known native contexts before a policy change. */
	private MailGateway $rawAccounts;
	/** Raw message reader used only behind the decorator. */
	private MailMessageGateway $rawMessages;
	/** Decorated account reader of tools. */
	private ScopedMailGateway $accounts;
	/** Decorated message reader of tools. */
	private ScopedMailMessageGateway $messages;
	/** @var list<string>|null selected accounts; null means unrestricted */
	private ?array $allowed = ['account:11'];
	/** Whether the operation can read policy. */
	private bool $available = true;

	/** @return void alice has two own accounts, bob a third; only alice's first is selected */
	protected function setUp(): void {
		$this->app = new FakeMailMessageApp();
		$this->app->withAccount(11, 'alice', 'Selected', 'alice@example.com')->withAccount(22, 'alice', 'Hidden', 'hidden@example.com')
			->withAccount(33, 'bob', 'Foreign', 'bob@example.com');
		$this->app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(22, ['id' => 2, 'name' => 'Hidden'])
			->withFolder(33, ['id' => 3, 'name' => 'Foreign']);
		$this->app->withMessage(1, ['id' => 50, 'subject' => 'Selected'])->withMessage(2, ['id' => 60, 'subject' => 'Hidden'])
			->withMessage(3, ['id' => 90, 'subject' => 'Foreign']);
		$reader = $this->createMock(ScopeReader::class);
		$reader->method('assertReadable')->willReturnCallback(function (string $uid, string $module): void {
			self::assertSame('mail', $module);
			if (!$this->available) { throw new PolicyUnavailable(); }
		});
		$reader->method('inScope')->willReturnCallback(fn (string $uid, string $module, string $id): bool => $this->allowed === null || in_array($id, $this->allowed, true));
		$scope = new MailResourceScope($reader);
		$this->rawAccounts = new MailGateway($this->app);
		$this->rawMessages = new MailMessageGateway($this->app);
		$this->accounts = new ScopedMailGateway($this->rawAccounts, $scope);
		$this->messages = new ScopedMailMessageGateway($this->rawMessages, $this->rawAccounts, $scope);
	}

	/** @return void accounts are filtered before labels and counts; a later restriction is not cached */
	public function testAccountListsAndLookupsNarrowNativeOwnership(): void {
		self::assertSame([11], array_column($this->accounts->accounts('alice'), 'id'));
		self::assertNull($this->accounts->ownedAccount('alice', 22));
		self::assertNull($this->accounts->ownedAccount('alice', 33));
		self::assertNull($this->accounts->ownedAccount('alice', 99));
		$native = $this->rawAccounts->ownedAccount('alice', 22);
		self::assertSame([], $this->accounts->mailboxes('alice', $native));
		$this->allowed = [];
		self::assertSame([], $this->accounts->accounts('alice'));
		$this->allowed = null;
		self::assertSame([11, 22], array_column($this->accounts->accounts('alice'), 'id'));
		self::assertSame([33], array_column($this->accounts->accounts('bob'), 'id'));
	}

	/** @return void known hidden, foreign and missing ids all give no native resource */
	public function testMessageAndMailboxIdsCannotBypassTheAccountScope(): void {
		self::assertSame(50, $this->messages->message('alice', 50)->getId());
		self::assertSame(1, $this->messages->mailbox('alice', 1)->getId());
		foreach ([60, 90, 99] as $id) { self::assertNull($this->messages->message('alice', $id)); }
		foreach ([2, 3, 99] as $id) { self::assertNull($this->messages->mailbox('alice', $id)); }
		self::assertSame([50], array_map(static fn (object $message): int => (int)$message->getId(), $this->messages->messages('alice', [50, 60, 90])));
	}

	/** @return void selected native resources still support every query, body search and thread operation */
	public function testSelectedContextsReachTheNativeQueriesWithoutChangingTheirResults(): void {
		$account = $this->rawAccounts->ownedAccount('alice', 11);
		$mailbox = $this->rawMessages->mailbox('alice', 1);
		$query = new FakeSearchQuery();
		$query->setThreaded(false);
		self::assertSame([1], array_map(static fn (object $box): int => (int)$box->getId(), $this->messages->mailboxes('alice', $account)));
		self::assertSame([1], array_column($this->accounts->mailboxes('alice', $account), 'id'));
		self::assertSame([50], $this->messages->messageIds('alice', $mailbox, $query, 10, null));
		$query->addBody('Body of 50');
		self::assertSame([50], $this->messages->bodyMatches('alice', $account, $mailbox, $query));
		$this->app->messages[50]['threadRootId'] = 'selected-thread';
		self::assertSame([50], array_map(static fn (object $message): int => (int)$message->getId(), $this->messages->thread('alice', $account, 'selected-thread')));
		self::assertSame(['id' => 11, 'name' => 'Selected', 'email' => 'alice@example.com'], $this->accounts->accountRow($account));
	}

	/** @return void hidden contexts are rejected before message-id queries, thread reads or body SEARCH */
	public function testHiddenContextsNeverReachQueriesOrImap(): void {
		$account = $this->rawAccounts->ownedAccount('alice', 22);
		$mailbox = $this->rawMessages->mailbox('alice', 2);
		$this->app->journal->exchangeArray([]);
		self::assertSame([], $this->messages->mailboxes('alice', $account));
		self::assertSame([], $this->messages->messageIds('alice', $mailbox, new \stdClass(), 10, null));
		self::assertSame([], $this->messages->bodyMatches('alice', $account, $mailbox, new \stdClass()));
		self::assertSame([], $this->messages->thread('alice', $account, 'hidden-root'));
		foreach ($this->app->serviceCalls() as $call) {
			self::assertStringNotContainsString('findIdsByQuery', $call);
			self::assertStringNotContainsString('getThread', $call);
			self::assertStringNotContainsString('Provider', $call);
			self::assertStringNotContainsString('imap:', $call);
		}
	}

	/** @return void an account-shaped context does not substitute for a fresh native ownership check */
	public function testFolderListsDoNotTrustAnAccountObjectsClaimedOwner(): void {
		$this->allowed = null;
		$context = new \OCA\Mcp\Tests\Unit\Tools\Mail\RecordingDouble('Account', [
			'getId' => static fn (): int => 33,
			'getUserId' => static fn (): string => 'alice',
		], $this->app->journal);
		self::assertSame([], $this->accounts->mailboxes('alice', $context));
		self::assertSame([], $this->messages->mailboxes('alice', $context));
	}

	/** @return iterable<string, array{string}> every resource-dependent public reader */
	public static function reads(): iterable {
		foreach (['accounts', 'ownedAccount', 'accountMailboxes', 'mailboxes', 'message', 'mailbox', 'messages', 'messageIds', 'bodyMatches', 'thread'] as $method) {
			yield $method => [$method];
		}
	}

	/** @return void policy unavailability has the same result before any existence-dependent read */
	#[DataProvider('reads')]
	public function testUnavailablePolicyStopsEveryPublicReadBeforeNativeExistence(string $method): void {
		$account = $this->rawAccounts->ownedAccount('alice', 11);
		$mailbox = $this->rawMessages->mailbox('alice', 1);
		$this->available = false;
		$this->app->journal->exchangeArray([]);
		$this->expectException(PolicyUnavailable::class);
		try {
			match ($method) {
				'accounts' => $this->accounts->accounts('alice'),
				'ownedAccount' => $this->accounts->ownedAccount('alice', 11),
				'accountMailboxes' => $this->accounts->mailboxes('alice', $account),
				'mailboxes' => $this->messages->mailboxes('alice', $account),
				'message' => $this->messages->message('alice', 50),
				'mailbox' => $this->messages->mailbox('alice', 1),
				'messages' => $this->messages->messages('alice', [50]),
				'messageIds' => $this->messages->messageIds('alice', $mailbox, new \stdClass(), 10, null),
				'bodyMatches' => $this->messages->bodyMatches('alice', $account, $mailbox, new \stdClass()),
				'thread' => $this->messages->thread('alice', $account, 'root'),
			};
		} finally { self::assertSame([], $this->app->journal->getArrayCopy()); }
	}

	/** @return void a newly added native gateway method cannot silently inherit an undecorated path */
	public function testDecoratorsOverrideEveryPublicGatewayMethod(): void {
		foreach ([MailGateway::class => ScopedMailGateway::class, MailMessageGateway::class => ScopedMailMessageGateway::class] as $raw => $decorated) {
			foreach ((new ReflectionClass($raw))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
				self::assertSame($decorated, (new \ReflectionMethod($decorated, $method->getName()))->getDeclaringClass()->getName(), $raw . '::' . $method->getName());
			}
		}
	}
}
