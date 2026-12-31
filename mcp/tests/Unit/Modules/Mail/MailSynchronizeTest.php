<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailSyncNative;
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Mail\Presentation\MailFreshness;
use OCA\Mcp\Modules\Mail\Reading\{ListMailboxesHandler, MailMessageReading, MailSynchronize, MailSyncState};
use OCA\Mcp\Modules\Mail\Sending\SendDraftId;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Modules\Mail\MailModule;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Lock\{ILockingProvider, LockedException};
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';

/** Explicit sync shares cooldowns across call paths and only invokes admitted native targets. */
final class MailSynchronizeTest extends TestCase {
	/** @return void An account request cannot repeat a folder refreshed moments earlier. */
	public function testSharedCooldownAndPruning(): void {
		$world = new MailScopeWorld($this);
		$old = ['55:folders' => ['attempt' => 1], '11:42' => ['attempt' => 1], '22:2' => ['attempt' => 1]];
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		$json = json_encode($old, JSON_THROW_ON_ERROR);
		$config->method('getUserValue')->willReturnCallback(static function () use (&$json): string { return $json; });
		$config->method('setUserValue')->willReturnCallback(static function (string $user, string $app, string $key, string $value) use (&$json): void {
			self::assertSame(['alice', 'mcp', MailSyncState::KEY], [$user, $app, $key]);
			$json = $value;
		});
		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects(self::exactly(2))->method('acquireLock');
		$locks->expects(self::exactly(2))->method('releaseLock');
		$state = new MailSyncState($config, $this->createStub(IUserConfig::class), $locks);
		$native = $this->createMock(MailSyncNative::class);
		$native->method('inventory')->willReturn([11 => [1, 4, 5], 22 => [2, 6, 7]]);
		$native->expects(self::once())->method('folders')->willReturn('synced');
		$called = [];
		$native->expects(self::exactly(3))->method('mailbox')->willReturnCallback(static function (string $actor, object $account, object $folder) use (&$called, &$json): string {
			self::assertSame(['alice', 11], [$actor, $account->getId()]);
			$id = $folder->getId();
			$called[] = $id;
			self::assertGreaterThanOrEqual(time() - 1, json_decode($json, true)['11:' . $id]['attempt']);
			return 'synced';
		});
		$reader = $this->createStub(ScopeReader::class);
		$reader->method('inScope')->willReturn(true);
		$sync = new MailSynchronize($world->accounts, $world->messages, new MailResourceScope($reader), $native, $state);
		self::assertSame('synced', $sync->run('alice', 'mailbox', null, 1)['outcomes'][0]['outcome']);
		$outcomes = $sync->run('alice', 'account', 11, null)['outcomes'];
		self::assertSame(['synced', 'cooldown', 'synced', 'synced'], array_column($outcomes, 'outcome'));
		self::assertSame(60, MailSyncState::INTERVAL);
		self::assertGreaterThanOrEqual(59, $outcomes[1]['retryAfterSeconds']);
		self::assertLessThanOrEqual(60, $outcomes[1]['retryAfterSeconds']);
		self::assertSame([1, 4, 5], $called);
		$stored = $state->read('alice');
		self::assertArrayNotHasKey('55:folders', $stored);
		self::assertArrayNotHasKey('11:42', $stored);
		self::assertSame($old['22:2'], $stored['22:2'], 'Hidden owned targets are not removed');
		$fresh = MailFreshness::messages($world->messages->mailbox('alice', 1), $stored, time());
		self::assertSame('mcp', $fresh['message_sync_source']);
		$mailbox = $world->messages->mailbox('alice', 1);
		self::assertSame(23, MailFreshness::messages($mailbox, $stored, $stored['11:1']['success'] + 23)['message_sync_age_seconds']);
		$anotherGeneration = $stored;
		$anotherGeneration['11:1']['generation'] = '891';
		self::assertNull(MailFreshness::messages($mailbox, $anotherGeneration, time())['message_sync_age_seconds']);
		$world->app->folders[1]['newToken'] = null;
		self::assertNull(MailFreshness::messages($world->messages->mailbox('alice', 1), $stored, time())['message_sync_age_seconds']);
	}

	/** @return void A live search spans admitted accounts and refreshes only their cached message folders. */
	public function testLiveSearchAcrossAccountsUsesOnlyMessageSync(): void {
		$world = new MailScopeWorld($this);
		$world->allowed = null;
		$reader = $this->createStub(ScopeReader::class);
		$reader->method('inScope')->willReturn(true);
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturn('{}');
		$config->method('getSystemValueBool')->willReturn(true);
		$state = new MailSyncState($config, $this->createStub(IUserConfig::class), $this->createStub(ILockingProvider::class));
		$native = $this->createMock(MailSyncNative::class);
		$native->method('inventory')->willReturn([11 => [1, 4, 5], 22 => [2, 6, 7]]);
		$native->expects(self::never())->method('folders');
		$native->expects(self::exactly(6))->method('mailbox')->willReturn('synced');
		$sync = new MailSynchronize($world->accounts, $world->messages, new MailResourceScope($reader), $native, $state);
		$receipts = $sync->beforeSearch('alice', ['live' => true]);
		self::assertSame([11, 22], array_column($receipts, 'accountId'));
		self::assertSame([1, 4, 5], array_column($receipts[0]['outcomes'], 'mailboxId'));
		self::assertSame([2, 6, 7], array_column($receipts[1]['outcomes'], 'mailboxId'));
	}

	/** @return void An invalid account/folder pair is rejected before the native adapter. */
	public function testMismatchedAccountAndFolderAreRefused(): void {
		[$sync, $native] = $this->scene(new MailScopeWorld($this));
		$native->expects(self::never())->method('admit');
		$this->expectException(ToolFailure::class);
		$sync->run('alice', 'mailbox', 22, 1);
	}

	/** @return void Folder tree synchronization requires the whole account. */
	public function testPartialFolderScopeRefusesTheAccountTreeWithSpecificReason(): void {
		$world = new MailScopeWorld($this);
		$world->allowed = ['mailbox:11:1'];
		[$sync, $native] = $this->scene($world, false);
		$native->expects(self::never())->method('admit');
		self::assertSame('account_scope_required', $sync->beforeFolders('alice', 11)['reason']);
		$this->expectExceptionMessage(\OCA\Mcp\Modules\Mail\Presentation\MailSyncMessages::treeScope());
		$sync->run('alice', 'folders', 11, null);
	}

	/** @return void Both account and all-account search check the 20-folder budget before any native effect. */
	public function testFolderBudgetRefusesBeforeTreeSyncAndSearch(): void {
		$world = new MailScopeWorld($this);
		for ($id = 100; $id < 118; ++$id) { $world->app->withFolder(11, ['id' => $id, 'name' => 'Extra ' . $id]); }
		[$sync, $native] = $this->scene($world);
		$native->expects(self::never())->method('folders');
		$native->expects(self::never())->method('mailbox');
		foreach ([fn () => $sync->run('alice', 'account', 11, null), fn () => $sync->beforeSearch('alice', ['live' => true])] as $call) {
			try {
				$call();
				self::fail('Expected sync budget refusal');
			} catch (ToolFailure $failure) {
				self::assertSame(\OCA\Mcp\Modules\Mail\Presentation\MailSyncMessages::folderLimit(), $failure->getMessage());
			}
		}
	}

	/** @return void Live listing runs exactly one sync, exposes its receipt and strips refresh aliases from pagination. */
	public function testListMessagesCanRefreshWithoutPassingRefreshToTheCard(): void {
		$world = new MailScopeWorld($this);
		[$sync, $native, $state] = $this->scene($world, pref: '{"11:1":{"attempt":[]}}');
		$native->expects(self::once())->method('mailbox')->willReturn('synced');
		$reading = new MailMessageReading($world->app, $world->accounts, $world->messages, $world->timezones, $world->links, $sync, $state);
		$result = $reading->listMessages(['mailbox_id' => 1, 'sync_before' => true, 'live' => true], 'alice', true);
		$data = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertTrue($data['from_cache']);
		self::assertSame('synced', $data['sync']['outcomes'][0]['outcome']);
		self::assertSame(['mailbox_id' => 1], $result['structuredContent']['mail']['navigation']['arguments']);
	}

	/** @return void Invalid state becomes an empty observation and is rewritten on the next sync attempt. */
	public function testMalformedStateIsIgnoredAndRepairedUnderLock(): void {
		$world = new MailScopeWorld($this);
		[$sync, $native, $state] = $this->scene($world, pref: '{not-json');
		$native->expects(self::once())->method('mailbox')->willReturn('partial');
		self::assertSame([], $state->read('alice'));
		$result = $sync->run('alice', 'mailbox', null, 1)['outcomes'][0];
		self::assertSame('partial', $result['outcome']);
		self::assertSame('initial_batch_incomplete', $result['reason']);
		self::assertSame(5000, $result['batchLimit']);
		self::assertTrue($result['retryable']);
		self::assertGreaterThan(0, $result['retryAfterSeconds']);
		self::assertArrayHasKey('11:1', $state->read('alice'));
		self::assertArrayNotHasKey('success', $state->read('alice')['11:1']);
	}

	/** @return void Cached endpoints remain readable even when the stored freshness record is malformed. */
	public function testCorruptPreferenceDoesNotBreakCachedEndpoints(): void {
		$world = new MailScopeWorld($this);
		[$sync, $native, $state] = $this->scene($world, pref: '{"11:1":{"attempt":1,"success":"invalid","generation":"7"}}');
		$native->expects(self::never())->method('mailbox');
		$native->expects(self::never())->method('folders');
		$reading = new MailMessageReading($world->app, $world->accounts, $world->messages, $world->timezones, $world->links, $sync, $state);
		$mailboxes = new ListMailboxesHandler($world->accounts, $world->links, sync: $sync, syncState: $state, messages: $world->messages);
		$answers = [
			$mailboxes->handle(['account_id' => 11], 'alice'),
			$reading->listMessages(['mailbox_id' => 1, 'sync_before' => false], 'alice'),
			$reading->searchMessages(['mailbox_id' => 1], 'alice'),
			$reading->readThread(['message_id' => 50], 'alice'),
		];
		foreach ($answers as $answer) {
			$data = json_decode($answer['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			self::assertTrue($data['from_cache']);
			$folder = ($data['folders'] ?? $data['mailboxes'])[0];
			self::assertNull($folder['message_sync_age_seconds']);
			self::assertSame('no_native_timestamp_or_verified_mcp_sync', $folder['message_sync_reason']);
		}
	}

	/** @return void A native conflict reports the wait enforced by the next request. */
	public function testConflictAndCooldownAgree(): void {
		[$sync, $native] = $this->scene(new MailScopeWorld($this));
		$native->expects(self::once())->method('mailbox')->willReturn('conflict');
		$first = $sync->run('alice', 'mailbox', null, 1)['outcomes'][0];
		self::assertSame('conflict', $first['outcome']);
		self::assertTrue($first['retryable']);
		$second = $sync->run('alice', 'mailbox', null, 1)['outcomes'][0];
		self::assertSame('cooldown', $second['outcome']);
		self::assertGreaterThanOrEqual($first['retryAfterSeconds'] - 1, $second['retryAfterSeconds']);
		self::assertLessThanOrEqual(60, $first['retryAfterSeconds']);
	}

	/** @return void Folder-only account grants never trigger a tree refresh. */
	public function testPartialAccountRefreshAdmitsOnlyTheSelectedFolder(): void {
		$world = new MailScopeWorld($this);
		$world->allowed = ['mailbox:11:1'];
		[$sync, $native] = $this->scene($world, false);
		$native->expects(self::once())->method('admit')->with('alice', self::callback(static fn (object $account): bool => $account->getId() === 11));
		$native->expects(self::never())->method('folders');
		$native->expects(self::once())->method('mailbox')->with('alice', self::anything(), self::callback(static fn (object $folder): bool => $folder->getId() === 1))->willReturn('synced');
		$result = $sync->run('alice', 'account', 11, null);
		self::assertSame([1], array_column($result['outcomes'], 'mailboxId'));
	}

	/** @return void Failed profile admission precedes getting the user lock or running native sync. */
	public function testNativeAdmissionStopsTheRequestBeforeEffects(): void {
		[$sync, $native] = $this->scene(new MailScopeWorld($this));
		$native->expects(self::once())->method('admit')->willThrowException(new \OCA\Mcp\Modules\Mail\MailUnavailableException());
		$native->expects(self::never())->method('inventory');
		$native->expects(self::never())->method('folders');
		$native->expects(self::never())->method('mailbox');
		$this->expectException(\OCA\Mcp\Modules\Mail\MailUnavailableException::class);
		$sync->run('alice', 'account', 11, null);
	}

	/** @return void A partial folder defers all later folders without spending their cooldown. */
	public function testAccountStopsAfterTheFirstPartialBatch(): void {
		[$sync, $native, $state] = $this->scene(new MailScopeWorld($this));
		$native->expects(self::once())->method('folders')->willReturn('synced');
		$native->expects(self::once())->method('mailbox')->willReturn('partial');
		$outcomes = $sync->run('alice', 'account', 11, null)['outcomes'];
		self::assertSame([null, 1, 4, 5], array_column($outcomes, 'mailboxId'));
		self::assertSame(['synced', 'partial', 'pending', 'pending'], array_column($outcomes, 'outcome'));
		foreach (array_slice($outcomes, 2) as $pending) {
			self::assertTrue($pending['retryable']);
			self::assertSame($outcomes[1]['retryAfterSeconds'], $pending['retryAfterSeconds']);
			self::assertSame('previous_folder_partial', $pending['reason']);
		}
		$stored = $state->read('alice');
		self::assertArrayNotHasKey('11:4', $stored);
		self::assertArrayNotHasKey('11:5', $stored);
	}

	/** @return iterable<string,array{bool,array<string,mixed>}> Locking configuration and public outcome. */
	public static function unavailableLocks(): iterable {
		yield 'disabled' => [false, ['outcome' => 'unavailable', 'retryable' => false]];
		yield 'busy' => [true, ['outcome' => 'conflict', 'retryable' => true, 'reason' => 'user_sync_in_progress', 'retryAfterSeconds' => 60]];
	}

	/** @return void A missing or busy lock prevents state reads, native work and releasing another request's lock. */
	#[DataProvider('unavailableLocks')]
	public function testUserLockRefusalDoesNotRunWork(bool $enabled, array $expected): void {
		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects($enabled ? self::once() : self::never())->method('acquireLock')->willThrowException(new LockedException('private lock'));
		$locks->expects(self::never())->method('releaseLock');
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn($enabled);
		$users = $this->createMock(IUserConfig::class);
		$users->expects(self::never())->method('clearCache');
		$state = new MailSyncState($config, $users, $locks);
		self::assertSame($expected, $state->exclusive('alice', static function (): array {
			self::fail('Sync work must wait for the user lock');
		}));
	}

	/** @return void Live search and live folder listing each request just the appropriate native operation. */
	public function testSearchAndFolderListUseTheRequestedRefresh(): void {
		$world = new MailScopeWorld($this);
		[$sync, $native, $state] = $this->scene($world);
		$native->expects(self::once())->method('folders')->willReturn('synced');
		$native->expects(self::once())->method('mailbox')->willReturn('synced');
		$listing = new ListMailboxesHandler($world->accounts, $world->links, sync: $sync, syncState: $state);
		$folders = json_decode($listing->handle(['account_id' => 11, 'sync_before' => true], 'alice')['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('synced', $folders['sync']['outcomes'][0]['outcome']);
		$reading = new MailMessageReading($world->app, $world->accounts, $world->messages, $world->timezones, $world->links, $sync, $state);
		$search = json_decode($reading->searchMessages(['mailbox_id' => 1, 'sync_before' => true], 'alice')['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('synced', $search['sync'][0]['outcomes'][0]['outcome']);
		self::assertSame('mcp', $search['folders'][0]['message_sync_source']);
	}

	/** @return iterable<string,array{int,string,bool}> Horde code and public failure handling. */
	public static function nativeFailures(): iterable {
		yield 'connection' => [\Horde_Imap_Client_Exception::SERVER_CONNECT, 'connection_failed', true];
		yield 'timeout' => [\Horde_Imap_Client_Exception::SERVER_READTIMEOUT, 'connection_failed', true];
		yield 'password' => [\Horde_Imap_Client_Exception::LOGIN_AUTHENTICATIONFAILED, 'authentication_refused', false];
	}

	/** @return void A wrapped protocol failure yields a safe reason and logs the class without native messages. */
	#[DataProvider('nativeFailures')]
	public function testProtocolFailureClassification(int $code, string $reason, bool $retryable): void {
		$log = $this->createMock(LoggerInterface::class);
		$log->expects(self::once())->method('warning')->with('Native Mail cache synchronization failed.',
			['exceptionClass' => \RuntimeException::class, 'reason' => $reason]);
		[$sync, $native] = $this->scene(new MailScopeWorld($this), logger: $log);
		$native->method('mailbox')->willThrowException(new \RuntimeException('sensitive wrapper', 0, new \Horde_Imap_Client_Exception('sensitive detail', $code)));
		$result = $sync->run('alice', 'mailbox', null, 1)['outcomes'][0];
		self::assertSame($reason, $result['reason']);
		self::assertSame($retryable, $result['retryable']);
		self::assertSame($retryable, isset($result['retryAfterSeconds']));
		if ($retryable) {
			self::assertGreaterThan(0, $result['retryAfterSeconds']);
			self::assertLessThanOrEqual(60, $result['retryAfterSeconds']);
		}
	}

	/** @return void A failed native request reports a safe reason. */
	public function testFailedSyncDoesNotPublishNativeErrorDetails(): void {
		[$sync, $native] = $this->scene(new MailScopeWorld($this));
		$native->expects(self::once())->method('mailbox')->willThrowException(new \RuntimeException('private native mailbox data'));
		$result = $sync->run('alice', 'mailbox', null, 1)['outcomes'][0];
		self::assertSame(['mailboxId' => 1, 'outcome' => 'failed', 'retryable' => false, 'reason' => 'native_sync_failed'], $result);
	}

	/** @return void Both alias flags cannot contradict one another. */
	public function testRefreshAliasesMustAgree(): void {
		$this->expectExceptionMessage(\OCA\Mcp\Modules\Mail\Presentation\MailSyncMessages::aliases());
		MailSynchronize::requested(['sync_before' => false, 'live' => true]);
	}

	/** @return array{MailSynchronize,MailSyncNative,MailSyncState} Test services and mutable preference. */
	private function scene(MailScopeWorld $world, bool $whole = true, string $pref = '{}', ?LoggerInterface $logger = null): array {
		$reader = $this->createStub(ScopeReader::class);
		$reader->method('inScope')->willReturn($whole);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		$config->method('getUserValue')->willReturnCallback(static function () use (&$pref): string { return $pref; });
		$config->method('setUserValue')->willReturnCallback(static function (string $actor, string $app, string $key, string $value) use (&$pref): void { $pref = $value; });
		$state = new MailSyncState($config, $this->createStub(IUserConfig::class), $this->createStub(ILockingProvider::class));
		$native = $this->createMock(MailSyncNative::class);
		$native->method('inventory')->willReturn([11 => [1, 4, 5]]);
		return [new MailSynchronize($world->accounts, $world->messages, new MailResourceScope($reader), $native, $state, $logger ?? new \Psr\Log\NullLogger()), $native, $state];
	}

	/** @return void Both aliases are strict and equivalent before lookup or send. */
	public function testAliasesAndCatalog(): void {
		self::assertSame(18, SendDraftId::from(['draft_id' => 18]));
		self::assertSame(18, SendDraftId::from(['message_id' => 18]));
		self::assertSame(18, SendDraftId::from(['draft_id' => 18, 'message_id' => 18]));
		self::assertTrue(MailSynchronize::requested(['live' => true]));
		self::assertFalse(MailSynchronize::requested(['sync_before' => false]));
		$definitions = array_column(array_map(static fn (string $tool): array => $tool::definition()->toArray(), MailModule::catalog()), null, 'name');
		self::assertSame(LegacyCatalogContract::MAIL_TOOLS_1_8_0['mail_sync'], $definitions['mail_sync']['operation']);
		foreach (LegacyCatalogContract::MAIL_ARGUMENTS_1_8_0 as $name => $keys) {
			foreach ($keys as $key) { self::assertArrayHasKey($key, $definitions[$name]['inputSchema']['properties']); }
		}
		$this->expectException(ToolFailure::class);
		SendDraftId::from(['draft_id' => 18, 'message_id' => 19]);
	}
}
