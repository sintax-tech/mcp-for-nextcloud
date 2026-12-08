<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Integration\ScopedMailGateway;
use OCA\Mcp\Modules\Mail\Integration\ScopedMailMessageGateway;
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeSearchQuery;
use PHPUnit\Framework\TestCase;

/** Exact mailbox selection admits its account as context, never its siblings or path descendants. */
final class MailMailboxScopeTest extends TestCase {
	/** @var list<string>|null current operation's selection; null is unrestricted */
	private ?array $items = ['mailbox:11:1'];
	/** Native fixture contains sibling and descendant names under the same account. */
	private FakeMailMessageApp $app;
	/** Tool-facing owned-account boundary. */
	private ScopedMailGateway $accounts;
	/** Tool-facing message boundary. */
	private ScopedMailMessageGateway $messages;
	/** Raw native fixture access, only for constructing stale caller contexts. */
	private MailMessageGateway $native;

	/** @return void all folders contain a message in the same native thread */
	protected function setUp(): void {
		$this->app = new FakeMailMessageApp();
		$this->app->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withAccount(22, 'alice', 'Other', 'other@example.com');
		foreach ([[11, 1, 'INBOX'], [11, 2, 'INBOX/Private'], [11, 3, 'Sent'], [22, 4, 'Other']] as [$account, $id, $name]) {
			$this->app->withFolder($account, ['id' => $id, 'name' => $name]);
			$this->app->withMessage($id, ['id' => $id * 10, 'subject' => $name, 'threadRootId' => 'shared-root']);
		}
		$reader = $this->createMock(ScopeReader::class);
		$reader->method('inScope')->willReturnCallback(fn (string $uid, string $module, string $id): bool =>
			$this->items === null || in_array($id, $this->items, true));
		$scope = new MailResourceScope($reader);
		$rawAccounts = new MailGateway($this->app);
		$this->native = new MailMessageGateway($this->app);
		$this->accounts = new ScopedMailGateway($rawAccounts, $scope);
		$this->messages = new ScopedMailMessageGateway($this->native, $rawAccounts, $scope);
	}

	/** @return void mailbox-only selection exposes the parent solely to locate the selected child */
	public function testParentContextDoesNotAdmitOtherFoldersOrTheirMessages(): void {
		self::assertSame([11], array_column($this->accounts->accounts('alice'), 'id'));
		$account = $this->accounts->ownedAccount('alice', 11);
		self::assertNotNull($account);
		self::assertNull($this->accounts->ownedAccount('alice', 22));
		self::assertSame([1], array_column($this->accounts->mailboxes('alice', $account), 'id'));
		self::assertSame([1], array_map(static fn (object $box): int => (int)$box->getId(), $this->messages->mailboxes('alice', $account)));
		self::assertNotNull($this->messages->message('alice', 10));
		foreach ([20, 30, 40, 999] as $id) { self::assertNull($this->messages->message('alice', $id)); }
	}

	/** @return void filtering precedes thread counts, paging and any IMAP body query */
	public function testThreadAndSearchNeverReturnUnselectedSiblings(): void {
		$account = $this->accounts->ownedAccount('alice', 11);
		self::assertNotNull($account);
		self::assertSame([10], array_map(static fn (object $message): int => (int)$message->getId(), $this->messages->thread('alice', $account, 'shared-root')));
		$hidden = $this->native->mailbox('alice', 2);
		$this->app->journal->exchangeArray([]);
		self::assertSame([], $this->messages->messageIds('alice', $hidden, new FakeSearchQuery(), 10, null));
		self::assertSame([], $this->messages->bodyMatches('alice', $account, $hidden, new FakeSearchQuery()));
		foreach ($this->app->serviceCalls() as $call) {
			self::assertStringNotContainsString('findIdsByQuery', $call);
			self::assertStringNotContainsString('imap:', $call);
		}
	}

	/** @return void selection is exact, real parent wins, and revocation changes the next call */
	public function testSelectionNeverTransfersByNameAccountOrStaleContext(): void {
		$this->items = ['mailbox:22:1'];
		self::assertNull($this->messages->mailbox('alice', 1));
		self::assertSame([], $this->accounts->accounts('alice'));
		$this->items = ['mailbox:11:1'];
		self::assertNotNull($this->messages->mailbox('alice', 1));
		$this->app->folders[1]['name'] = 'Renamed';
		self::assertNotNull($this->messages->mailbox('alice', 1));
		$this->items = [];
		self::assertNull($this->messages->mailbox('alice', 1));
		self::assertSame([], $this->accounts->accounts('alice'));
	}

	/** @return void a whole account remains the union alternative; another selected mailbox never widens its siblings */
	public function testWholeAccountAndExactMailboxAreUnionAlternatives(): void {
		$this->items = ['account:11', 'mailbox:22:4'];
		self::assertSame([11, 22], array_column($this->accounts->accounts('alice'), 'id'));
		foreach ([1, 2, 3, 4] as $id) { self::assertNotNull($this->messages->mailbox('alice', $id)); }
		$this->items = null;
		self::assertSame([11, 22], array_column($this->accounts->accounts('alice'), 'id'));
	}

	/** @return void unreadable policy is never converted to an absent folder or a permissive account */
	public function testPolicyFailurePrecedesAnyMailboxDecision(): void {
		$reader = $this->createMock(ScopeReader::class);
		$reader->method('assertReadable')->willThrowException(new PolicyUnavailable());
		$reader->expects($this->never())->method('inScope');
		$this->expectException(PolicyUnavailable::class);
		(new MailResourceScope($reader))->allowsMailbox('alice', 11, 1);
	}
}
