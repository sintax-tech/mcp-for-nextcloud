<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, MailTagKeywordWriter, MailTagWriteFailure, MailVersionProfile};
use OCA\Mcp\Modules\Mail\Locating\MailMessageScope;
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailTagMessages};
use OCA\Mcp\Modules\Mail\Reading\{MailMessageSearch, MailSearchCriteria};
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';

/** Native search and verified tag changes on the exact Mail 6 profile. */
final class Mail6SearchAndTagsTest extends TestCase {
	/** @return void Native UIDs only narrow the cache query; the cache still applies recipient and paging filters. */
	public function testBodySearchComposesWithCacheFiltersAndScope(): void {
		$mail = $this->mail();
		$mail->withMessage(1, ['id' => 8, 'uid' => 18, 'body' => 'keyword', 'from' => [['Other', 'other@example.com']]]);
		$mail->withMessage(1, ['id' => 9, 'uid' => 19, 'body' => 'unrelated']);
		$mail->withMessage(2, ['id' => 10, 'uid' => 20, 'body' => 'keyword']);
		$gateway = new MailMessageGateway($mail);
		$scope = MailMessageScope::resolve(new MailGateway($mail), $gateway, 'alice', 11, 1, true, time());
		$page = (new MailMessageSearch($mail, $gateway))->page('alice', $scope,
			new MailSearchCriteria(from: ['sender@'], to: ['alice@'], body: 'keyword', unread: true), 1, null);
		self::assertSame([7], array_map(static fn (array $row): int => $row['message']->getId(), $page['messages']));
		self::assertFalse($page['hasMore']);
		$calls = $mail->journal->getArrayCopy();
		self::assertCount(1, array_keys($calls, 'MailManager::findMessages'));
		self::assertNotContains('Provider::findMatches', $calls);
		self::assertContains('MessageMapper::findIdsByQuery', $calls);
	}

	/** @return void Body search caps the number of admitted folders before contacting IMAP. */
	public function testBodyScopeRejectsTooManyFoldersBeforeNativeSearch(): void {
		$mail = $this->mail();
		for ($id = 3; $id <= MailMessageScope::MAX_BODY_FOLDERS + 1; $id++) {
			$mail->withFolder(11, ['id' => $id, 'name' => 'Folder ' . $id]);
		}
		$this->expectException(ToolFailure::class);
		try {
			MailMessageScope::resolve(new MailGateway($mail), new MailMessageGateway($mail), 'alice', 11, null, true, time());
		} finally {
			self::assertNotContains('MailManager::findMessages', $mail->journal->getArrayCopy());
		}
	}

	/** @return void A JMAP account does not enter the IMAP body-search implementation. */
	public function testBodySearchRefusesJmap(): void {
		$mail = $this->mail();
		$mail->accountSettings[11]['imap'] = false;
		[$account, $mailbox] = array_values($this->found($mail));
		$this->expectExceptionMessage(MailMessages::jmapUnsupported());
		try {
			(new MailMessageGateway($mail))->bodyMatches('alice', $account, $mailbox, $mail->newSearchQuery('alice'));
		} finally {
			self::assertNotContains('MailManager::findMessages', $mail->journal->getArrayCopy());
		}
	}

	/** @return void Add and remove in one validated selection, preserving other flags and cache links. */
	public function testTagWriteReadsBackKeywordsBeforeNativeCacheUpdate(): void {
		$mail = $this->mail();
		$mail->messages[7]['serverFlags'] = ['$label1', '\\seen'];
		$mail->tags()->links['alice:<m7@example.com>'] = [1, 99];
		$this->apply($mail, [2], [1]);
		self::assertSame(['\\seen', '$label2'], $mail->messages[7]['serverFlags']);
		self::assertSame([99, 2], $mail->tags()->links['alice:<m7@example.com>']);
		self::assertSame([false], $mail->cachedClients);
		$calls = $mail->journal->getArrayCopy();
		self::assertCount(1, array_keys($calls, 'imap:select'));
		self::assertCount(1, array_keys($calls, 'imap:permflags'));
		self::assertCount(2, array_keys($calls, 'FetchResults::offsetGet'));
		self::assertCount(1, array_keys($calls, 'Message::resetUpdatedFields'));
		self::assertGreaterThan(array_keys($calls, 'FetchResults::offsetGet')[1], array_search('MessageMapper::updateBulk', $calls, true));
		self::assertNotContains('MailManager::isPermflagsEnabled', $calls);
		self::assertNotContains('MailManager::tagMessagesWithClient', $calls);
	}

	/** @return void Losing the selection after the first STORE stops the remaining changes and the cache update. */
	public function testTagWriteStopsBeforeSecondStoreAfterSelectionLoss(): void {
		$mail = $this->mail();
		$mail->messages[7]['serverFlags'] = ['$label1'];
		$mail->tags()->links['alice:<m7@example.com>'] = [1];
		$mail->dropSelectionAfterStore = true;
		try {
			$this->apply($mail, [2], [1]);
			self::fail('Lost writable selection was treated as success');
		} catch (MailTagWriteFailure) {
			self::assertSame([1], $mail->tags()->links['alice:<m7@example.com>']);
		}
		$calls = $mail->journal->getArrayCopy();
		self::assertCount(1, array_keys($calls, 'imap:store:-$label1'));
		self::assertNotContains('imap:store:+$label2', $calls);
		self::assertNotContains('MessageMapper::updateBulk', $calls);
	}

	/** @return iterable<string,array{string,bool,bool}> Fault, whether STORE starts and whether the cache update is attempted. */
	public static function faults(): iterable {
		yield ['permflags', false, false];
		yield ['readonly', false, false];
		yield ['identity', false, false];
		yield ['generation', false, false];
		yield ['missing flags', false, false];
		yield ['lost reply', true, false];
		yield ['late generation', true, false];
		yield ['unverified', true, false];
		yield ['cache', true, true];
	}

	/** @return void Failing a guard or server read-back cannot persist a false result. */
	#[DataProvider('faults')]
	public function testTagWriteFailurePreservesCache(string $fault, bool $store, bool $updatesCache): void {
		$mail = $this->mail();
		$mail->permanentKeywords = $fault !== 'permflags';
		$mail->openMode = $fault === 'readonly' ? \Horde_Imap_Client::OPEN_READONLY : \Horde_Imap_Client::OPEN_READWRITE;
		$mail->cacheWriteFails = $fault === 'cache';
		if ($fault === 'identity') {
			$mail->messages[7]['serverMessageId'] = '<different@example.com>';
		} elseif ($fault === 'generation') {
			$mail->uidValidityAfterFetch['INBOX'] = '8';
		} elseif ($fault === 'missing flags') {
			$mail->omittedItems = [\Horde_Imap_Client::FETCH_FLAGS];
		} elseif ($fault === 'lost reply') {
			$mail->onFetch = static fn () => in_array('imap:store:+$label2', $mail->imapCommands(), true) ? false : true;
		} elseif ($fault === 'late generation') {
			$mail->onFetch = static function () use ($mail): bool {
				if (in_array('imap:store:+$label2', $mail->imapCommands(), true)) {
					$mail->uidValidityAfterFetch['INBOX'] = '8';
				}
				return true;
			};
		} elseif ($fault === 'unverified') {
			$mail->onStore = static fn () => false;
		}
		try {
			$this->apply($mail, [2], []);
			self::fail('The effect was accepted');
		} catch (ToolFailure|MailTagWriteFailure $failure) {
			self::assertSame($store, $failure instanceof MailTagWriteFailure);
			if ($fault === 'permflags') {
				self::assertSame(MailTagMessages::keywordsUnavailable(), $failure->getMessage());
			}
		}
		self::assertSame([], $mail->tags()->links);
		$calls = $mail->journal->getArrayCopy();
		self::assertCount($store ? 1 : 0, array_keys($calls, 'imap:store:+$label2'));
		self::assertCount($updatesCache ? 1 : 0, array_keys($calls, 'MessageMapper::updateBulk'));
		self::assertNotContains('imap:reconnect', $calls);
	}

	/** @param list<int> $add Added tags. @param list<int> $remove Removed tags. */
	private function apply(FakeMailMessageApp $mail, array $add, array $remove): void {
		$mapper = $mail->tagMapper('alice');
		$tags = [];
		foreach ([...$add, ...$remove] as $id) {
			$tags[$id] = $mapper->getTagForUser($id, 'alice');
		}
		(new MailTagKeywordWriter($mail))->apply('alice', $this->found($mail), $mapper, $tags, $add, $remove);
	}

	/** @return array{account:object,mailbox:object,message:object} Admitted source. */
	private function found(FakeMailMessageApp $mail): array {
		$manager = $mail->mailManager('alice');
		return ['account' => $mail->accountService('alice')->find('alice', 11),
			'mailbox' => $manager->getMailbox('alice', 1), 'message' => $manager->getMessage('alice', 7)];
	}

	/** @return FakeMailMessageApp Native stubs on the known version. */
	private function mail(): FakeMailMessageApp {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('6.0.1');
		$mail = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com');
		$mail->profile = new MailVersionProfile($apps, static fn (): bool => true);
		return $mail->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(11, ['id' => 2, 'name' => 'Archive'])
			->withMessage(1, ['id' => 7, 'uid' => 17, 'body' => 'keyword']);
	}
}
