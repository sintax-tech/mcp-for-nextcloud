<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Locating\MailMessageScope;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\Reading\{ListAccountsHandler, ListMailboxesHandler, MailMessageReading, MailMessageTools};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Published read work must filter before limits, skipped folders, references, counters and native body reads. */
final class MailScopedReadingTest extends TestCase {
	/** Native app plus scope shared by the handlers and their legacy facade. */
	private MailScopeWorld $world;

	/** @return void the selected, hidden and foreign messages have the same thread id */
	protected function setUp(): void { $this->world = new MailScopeWorld($this); }

	/** @return void accounts and mailbox paging expose only the admitted account's folders */
	public function testAccountAndFolderPagesAreScopedBeforeProjectionAndPaging(): void {
		$w = $this->world;
		$accounts = $this->decode((new ListAccountsHandler($w->accounts))->handle([], 'alice'));
		self::assertSame([11], array_column($accounts['accounts'], 'id'));
		$page = $this->decode((new ListMailboxesHandler($w->accounts, $w->links))->handle(['account_id' => 11, 'limit' => 1], 'alice'));
		self::assertSame(3, $page['mailboxCount']);
		self::assertCount(1, $page['mailboxes']);
		self::assertSame(1, $page['nextOffset']);
		$w->allowed = [];
		self::assertSame([], $this->decode((new ListAccountsHandler($w->accounts))->handle([], 'alice'))['accounts']);
	}

	/** @return void hidden unsynchronized folders and excess folders cannot affect skipped, folder budgets or body search */
	public function testSearchFiltersBeforeFolderBudgetsAndSkippedMetadata(): void {
		$w = $this->world;
		$w->app->withFolder(22, ['id' => 10, 'name' => 'Secret never synchronized', 'cached' => false]);
		for ($i = 0; $i <= MailMessageScope::MAX_FOLDERS; $i++) {
			$w->app->withFolder(22, ['id' => 100 + $i, 'name' => 'Secret ' . $i]);
		}
		$out = $this->call('mail_search_messages', ['body' => 'Body']);
		self::assertSame([50], array_column($out['messages'], 'id'));
		self::assertSame([1, 4, 5], array_column($out['folders'], 'mailboxId'));
		self::assertSame([], $out['skippedFolders']);
		self::assertFalse($out['hasMore']);
		self::assertNull($out['nextCursor']);
		self::assertSame(['imap:search', 'imap:search', 'imap:search'], $w->app->imapCommands());
		self::assertStringNotContainsString('Secret', json_encode($out, JSON_THROW_ON_ERROR));
	}

	/** @return void a shared thread id never imports another account into counts, projections or links */
	public function testThreadCountsAndReadReferencesUseOnlyTheSelectedAccount(): void {
		$out = $this->call('mail_read_thread', ['message_id' => 50]);
		self::assertSame([50], array_column($out['messages'], 'id'));
		self::assertSame(1, $out['threadSize']);
		self::assertFalse($out['truncated']);
		$read = $this->call('mail_read_message', ['message_id' => 50]);
		self::assertSame(50, $read['message']['id']);
		self::assertStringNotContainsString('Subject 60', json_encode([$out, $read], JSON_THROW_ON_ERROR));
		self::assertContains('imap:body', $this->world->app->imapCommands());
	}

	/** @return void a thread shared across sibling folders is filtered before its public count and truncation */
	public function testMailboxOnlyThreadAndSearchHideSiblingNamesCountsAndSkippedFolders(): void {
		$w = $this->world;
		$w->allowed = ['mailbox:11:1'];
		$w->app->withMessage(4, ['id' => 51, 'subject' => 'Hidden sibling subject', 'threadRootId' => '<shared@example.com>']);
		$w->app->withFolder(11, ['id' => 10, 'name' => 'Hidden unsynchronized sibling', 'cached' => false]);
		$thread = $this->call('mail_read_thread', ['message_id' => 50, 'limit' => 1]);
		self::assertSame([50], array_column($thread['messages'], 'id'));
		self::assertSame(1, $thread['threadSize']);
		self::assertFalse($thread['truncated']);
		$search = $this->call('mail_search_messages', ['body' => 'Body']);
		self::assertSame([1], array_column($search['folders'], 'mailboxId'));
		self::assertSame([], $search['skippedFolders']);
		self::assertStringNotContainsString('Hidden', json_encode([$thread, $search], JSON_THROW_ON_ERROR));
	}

	/** @return iterable<string, array{string, string, int, string}> hidden ids and nonexistent ids must have the same refusal */
	public static function hiddenReads(): iterable {
		yield 'account folders' => ['mail_list_mailboxes', 'account_id', 22, MailMessages::accountNotFound()];
		yield 'account search' => ['mail_search_messages', 'account_id', 22, MailMessages::accountNotFound()];
		yield 'folder listing' => ['mail_list_messages', 'mailbox_id', 2, MailMessages::mailboxNotFound()];
		yield 'folder search' => ['mail_search_messages', 'mailbox_id', 2, MailMessages::mailboxNotFound()];
		yield 'body' => ['mail_read_message', 'message_id', 60, MailMessages::messageNotFound()];
		yield 'thread' => ['mail_read_thread', 'message_id', 60, MailMessages::messageNotFound()];
	}

	/** @return void hidden resources never disclose contents or reach IMAP */
	#[DataProvider('hiddenReads')]
	public function testHiddenAndMissingResourcesHaveTheSameFailure(string $tool, string $key, int $id, string $failure): void {
		foreach ([$id, 999999] as $candidate) {
			try {
				if ($tool === 'mail_list_mailboxes') {
					(new ListMailboxesHandler($this->world->accounts, $this->world->links))->handle([$key => $candidate], 'alice');
				} else { $this->call($tool, [$key => $candidate]); }
				self::fail('Hidden or missing resource was admitted');
			} catch (ToolFailure $e) { self::assertSame($failure, $e->getMessage()); }
		}
		self::assertSame([], $this->world->app->imapCommands());
	}

	/** @return void the meeting/card-facing read factory observes the next operation's scope too */
	public function testInjectedReadWorkCannotReconstructAnUnscopedGateway(): void {
		$w = $this->world;
		$reading = new MailMessageReading($w->app, $w->accounts, $w->messages, $w->timezones, $w->links);
		self::assertSame([50], array_column($this->decode($reading->searchMessages([], 'alice'))['messages'], 'id'));
		$w->allowed = [];
		self::assertSame([], $this->decode($reading->searchMessages([], 'alice'))['messages']);
		$this->expectException(ToolFailure::class);
		$reading->readMessage(['message_id' => 50], 'alice');
	}

	/** @param string $tool read tool name @param array<string,mixed> $arguments validated arguments @return array<string,mixed> payload */
	private function call(string $tool, array $arguments): array {
		$w = $this->world;
		return $this->decode((new MailMessageTools($w->app, $w->accounts, $w->messages, $w->timezones, $w->links))->call($tool, $arguments, 'alice'));
	}

	/** @param array<string,mixed> $result MCP text result @return array<string,mixed> decoded payload */
	private function decode(array $result): array { return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR); }
}
