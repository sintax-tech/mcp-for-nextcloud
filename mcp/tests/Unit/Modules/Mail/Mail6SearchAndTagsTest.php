<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailFlagSession, MailGateway, MailMessageGateway, MailTagGateway, MailTagKeywordWriter, MailTagSession, MailTagWriteFailure, MailVersionProfile};
use OCA\Mcp\Modules\Mail\Locating\{MailMessageLocator, MailMessageScope};
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailTagMessages};
use OCA\Mcp\Modules\Mail\Reading\{MailMessageSearch, MailSearchCriteria};
use OCA\Mcp\Modules\Mail\Tagging\{MailTagPlan, MailTagSelection, SetTagsHandler, SetTagsPreview};
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, RecordingDouble};
use OCP\IConfig;
use Psr\Container\ContainerInterface;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';
require_once __DIR__ . '/../../../stubs/OCA/Mail/Db/TagMapper.php';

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
		self::assertCount(1, array_keys($calls, 'imap:logout'));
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
		yield ['login', false, false];
		yield ['select', false, false];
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
		$mail->loginFails = $fault === 'login';
		$mail->selectFails = $fault === 'select';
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
			$reason = match ($fault) {
				'permflags' => MailTagMessages::keywordsUnavailable(),
				'readonly' => MailTagMessages::readOnly(),
				'login', 'select' => MailTagMessages::unavailable(),
				default => null,
			};
			if ($reason !== null) { self::assertSame($reason, $failure->getMessage()); }
		}
		self::assertSame([], $mail->tags()->links);
		$calls = $mail->journal->getArrayCopy();
		self::assertCount($store ? 1 : 0, array_keys($calls, 'imap:store:+$label2'));
		self::assertCount($updatesCache ? 1 : 0, array_keys($calls, 'MessageMapper::updateBulk'));
		self::assertNotContains('imap:reconnect', $calls);
		self::assertCount(1, array_keys($calls, 'imap:logout'));
	}

	/** @return void The confirmation path selects the Mail 6 writer and reports its verified receipt. */
	public function testConfirmedTagsUseProfileWriterAndReportBothEffects(): void {
		$mail = $this->mail();
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn($mail->tagMapper('alice'));
		$gateway = new MailTagGateway($mail, $container, new MailTagSession($mail));
		$selection = new MailTagSelection(new MailMessageLocator(new MailGateway($mail), new MailMessageGateway($mail)), $gateway);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$plans = new MailTagPlan(new PlanState($config));
		$args = ['message_id' => 7, 'add' => [2]];
		$plan = (new SetTagsPreview($selection, $plans))->plan($args, 'alice');
		self::assertContains(MailTagMessages::keywordPlan(), array_column($plan['warnings'], 'message'));
		self::assertSame([], $mail->imapCommands());
		$result = (new SetTagsHandler($selection, $plans, $gateway))->handle($args + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['verified', 'verified', [2]], [$receipt['outcome'], $receipt['imapKeywords'], array_column($receipt['tags'], 'id')]);
		self::assertSame([MailTagMessages::keywordsVerified(), MailTagMessages::copies()], $receipt['notes']);
		self::assertCount(1, array_keys($mail->imapCommands(), 'imap:store:+$label2'));
		self::assertNotContains('MailManager::tagMessagesWithClient', $mail->journal->getArrayCopy());
	}

	/** @return iterable<string,array{string,list<string>}> Refusal reason and native labels. */
	public static function rejectedLabels(): iterable {
		yield 'generation' => ['generation', ['$label1']];
		yield 'message id' => ['id', ['$label1']];
		foreach (['with space', '(label)', 'percent%', 'star*', 'quote"', 'slash\\', 'bracket]', 'é'] as $invalid) {
			yield $invalid => ['syntax', [$invalid]];
		}
		foreach (['$junk', '$NotJunk', '$MDNSent', '$Forwarded', 'Junk', 'NotJunk'] as $reserved) {
			yield $reserved => ['reserved', [$reserved]];
		}
		yield 'duplicate' => ['duplicate', ['$Label1', '$label1']];
	}

	/** @return void Invalid native labels and missing identity are rejected before a client is opened. */
	#[DataProvider('rejectedLabels')]
	public function testWriterRefusesInvalidIdentityOrLabels(string $reason, array $labels): void {
		$mail = $this->mail();
		if ($reason === 'generation') { $mail->folders[1]['newToken'] = null; }
		if ($reason === 'id') { $mail->messages[7]['messageId'] = ''; }
		$expected = match ($reason) {
			'generation' => MailMessages::messageChanged(),
			'id' => MailTagMessages::missingId(),
			'syntax' => MailTagMessages::invalidKeyword(),
			'reserved' => MailTagMessages::reservedKeyword(),
			'duplicate' => MailTagMessages::duplicateKeyword(),
		};
		$tags = [];
		foreach ($labels as $index => $label) {
			$tags[$index + 1] = new RecordingDouble('Tag', ['getImapLabel' => static fn (): string => $label], $mail->journal);
		}
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage($expected);
		try {
			(new MailTagKeywordWriter($mail))->apply('alice', $this->found($mail), $mail->tagMapper('alice'), $tags, array_keys($tags), []);
		} finally {
			self::assertSame([], $mail->cachedClients);
			self::assertSame([], $mail->imapCommands());
		}
	}

	/** @return void Case-insensitive existing keywords skip STORE and still update the local association. */
	public function testExistingKeywordWithDifferentCaseSkipsStore(): void {
		$mail = $this->mail();
		$mail->messages[7]['serverFlags'] = ['$LABEL2'];
		$this->apply($mail, [2], []);
		self::assertSame(['$LABEL2'], $mail->messages[7]['serverFlags']);
		self::assertSame([2], $mail->tags()->links['alice:<m7@example.com>']);
		self::assertNotContains('imap:store:+$label2', $mail->imapCommands());
		self::assertCount(1, array_keys($mail->imapCommands(), 'imap:logout'));
	}

	/** @return iterable<string,array{int,?string,bool}> First selection that changes, mailbox and PERMANENTFLAGS expectation. */
	public static function selectionLosses(): iterable {
		yield 'lost before PERMANENTFLAGS' => [1, null, false];
		yield 'different folder before PERMANENTFLAGS' => [1, 'Archive', false];
		yield 'lost after PERMANENTFLAGS' => [3, null, true];
		yield 'different folder before FETCH' => [5, 'Archive', true];
	}

	/** @return void Commands that can select or reconnect must follow an admitted selection. */
	#[DataProvider('selectionLosses')]
	public function testSelectionLossStopsBeforeNativeRead(int $at, ?string $replacement, bool $permflags): void {
		$mail = $this->mail();
		$found = $this->found($mail);
		$probes = 0;
		$client = new RecordingDouble('Client', [
			'currentMailbox' => static function () use (&$probes, $at, $replacement): ?array {
				$name = ++$probes < $at ? 'INBOX' : $replacement;
				return $name === null ? null : ['mailbox' => $name, 'mode' => \Horde_Imap_Client::OPEN_READWRITE];
			},
			'status' => static fn (string $folder, int $item): array => $item === \Horde_Imap_Client::STATUS_PERMFLAGS ? ['permflags' => ['\\*']] : ['uidvalidity' => 7],
		], $mail->journal);
		$this->expectException(ToolFailure::class);
		try {
			(new MailFlagSession($client, $mail->imapMessageMapper('alice'), $found['mailbox']))->changeKeywords($found['message'], ['$label1' => true], '7');
		} finally {
			$calls = $mail->journal->getArrayCopy();
			self::assertNotContains('Client::fetch', $calls);
			self::assertCount($permflags ? ($at === 5 ? 3 : 2) : 0, array_keys($calls, 'Client::status'));
		}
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
