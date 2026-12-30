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
use OCA\Mcp\Modules\Mail\Reading\{MailSynchronize, MailSyncState};
use OCA\Mcp\Modules\Mail\Sending\SendDraftId;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Modules\Mail\MailModule;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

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
		$native->expects(self::once())->method('folders');
		$called = [];
		$native->expects(self::exactly(3))->method('mailbox')->willReturnCallback(static function (string $actor, object $account, object $folder) use (&$called): bool {
			self::assertSame(['alice', 11], [$actor, $account->getId()]);
			$called[] = $folder->getId();
			return true;
		});
		$reader = $this->createStub(ScopeReader::class);
		$reader->method('inScope')->willReturn(true);
		$sync = new MailSynchronize($world->accounts, $world->messages, new MailResourceScope($reader), $native, $state);
		self::assertSame('synced', $sync->run('alice', 'mailbox', null, 1)['outcomes'][0]['outcome']);
		$outcomes = $sync->run('alice', 'account', 11, null)['outcomes'];
		self::assertSame(['synced', 'cooldown', 'synced', 'synced'], array_column($outcomes, 'outcome'));
		self::assertSame([1, 4, 5], $called);
		$stored = $state->read('alice');
		self::assertArrayNotHasKey('55:folders', $stored);
		self::assertArrayNotHasKey('11:42', $stored);
		self::assertSame($old['22:2'], $stored['22:2'], 'Hidden owned targets are not removed');
		$fresh = MailFreshness::messages($world->messages->mailbox('alice', 1), $stored, time());
		self::assertSame('mcp', $fresh['message_sync_source']);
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
		$native->expects(self::exactly(6))->method('mailbox')->willReturn(true);
		$sync = new MailSynchronize($world->accounts, $world->messages, new MailResourceScope($reader), $native, $state);
		$receipts = $sync->beforeSearch('alice', ['live' => true]);
		self::assertSame([11, 22], array_column($receipts, 'accountId'));
		self::assertSame([1, 4, 5], array_column($receipts[0]['outcomes'], 'mailboxId'));
		self::assertSame([2, 6, 7], array_column($receipts[1]['outcomes'], 'mailboxId'));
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
