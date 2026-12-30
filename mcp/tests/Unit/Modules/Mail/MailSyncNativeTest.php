<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mail\Account;
use OCA\Mail\Db\Mailbox;
use OCA\Mail\Exception\{IncompleteSyncException, MailboxLockedException};
use OCA\Mail\IMAP\{IMAPClientFactory, MailboxSync};
use OCA\Mail\Service\Sync\{ImapToDbSynchronizer, SyncService};
use OCA\Mcp\Modules\Mail\Integration\{MailServices, MailSyncNative, MailSyncProfile, MailVersionProfile};
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\{LoggerInterface, NullLogger};

/** Exercises the adapter against the checked native method shapes. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailSyncNativeTest extends TestCase {
	/** @return void Legacy sync uses all incremental criteria, never force, and updates stats on the same client. */
	public function testLegacyAdapterSyncsIncrementallyAndClosesTheClient(): void {
		$profile = $this->profile('5.12.5');
		[$native, $account, $folder, $logger, $services, $container] = $this->adapter($profile);
		self::assertSame('client_stats', $profile->mode());
		$services->method('isEnabledFor')->willReturn(true);
		$services->method('versionProfile')->willReturn($this->version('5.12.5'));
		$native->admit('alice', $account);
		$client = $this->createMock(\Horde_Imap_Client_Socket::class);
		$client->expects(self::once())->method('logout');
		$factory = $this->createMock(IMAPClientFactory::class);
		$factory->expects(self::once())->method('getClient')->with($account, true)->willReturn($client);
		$services->expects(self::once())->method('clientFactory')->with('alice')->willReturn($factory);
		$worker = $this->createMock(ImapToDbSynchronizer::class);
		$criteria = \Horde_Imap_Client::SYNC_NEWMSGSUIDS | \Horde_Imap_Client::SYNC_FLAGSUIDS | \Horde_Imap_Client::SYNC_VANISHEDUIDS;
		$worker->expects(self::once())->method('sync')->with($account, $client, $folder, $logger, $criteria, null, false, false)->willReturn(true);
		$folders = $this->createMock(MailboxSync::class);
		$folders->expects(self::once())->method('syncStats')->with($client, $folder);
		$container->method('get')->willReturnMap([[ImapToDbSynchronizer::class, $worker], [MailboxSync::class, $folders]]);
		self::assertSame('synced', $native->mailbox('alice', $account, $folder));
	}

	/** @return iterable<string,array{string,class-string,string}> Profile, native exception and expected outcome. */
	public static function nativeStops(): iterable {
		foreach (['5.12.5', '6.0.1'] as $version) {
			yield "$version partial" => [$version, IncompleteSyncException::class, 'partial'];
			yield "$version locked" => [$version, MailboxLockedException::class, 'conflict'];
		}
	}

	/** @return void Postponed native syncs are classified. Legacy failures always close the borrowed client. */
	#[DataProvider('nativeStops')]
	public function testNativePartialAndLockOutcomes(string $version, string $exception, string $outcome): void {
		$profile = $this->profile($version);
		[$native, $account, $folder, , $services, $container] = $this->adapter($profile);
		$modern = $version === '6.0.1';
		self::assertSame($modern ? 'mail6' : 'client_stats', $profile->mode());
		if ($modern) {
			$services->expects(self::never())->method('clientFactory');
			$worker = $this->createMock(SyncService::class);
			$worker->expects(self::once())->method('syncMailbox')->willThrowException(new $exception());
			$container->expects(self::once())->method('get')->with(SyncService::class)->willReturn($worker);
		} else {
			$client = $this->createMock(\Horde_Imap_Client_Socket::class);
			$client->expects(self::once())->method('logout');
			$factory = $this->createStub(IMAPClientFactory::class);
			$factory->method('getClient')->willReturn($client);
			$services->method('clientFactory')->willReturn($factory);
			$worker = $this->createMock(ImapToDbSynchronizer::class);
			$worker->expects(self::once())->method('sync')->willThrowException(new $exception());
			$container->expects(self::once())->method('get')->with(ImapToDbSynchronizer::class)->willReturn($worker);
		}
		self::assertSame($outcome, $native->mailbox('alice', $account, $folder));
	}

	/** @return void An unbounded native batch closes discovery and runtime admission. */
	public function testOversizedBatchFailsAdmission(): void {
		$profile = $this->profile('5.12.5', 5001);
		self::assertNull($profile->mode());
		[$native, $account, , , $services, $container] = $this->adapter($profile);
		$services->method('isEnabledFor')->willReturn(true);
		$services->method('versionProfile')->willReturn($this->version('5.12.5'));
		$container->expects(self::never())->method('get');
		$this->expectException(MailUnavailableException::class);
		$native->admit('alice', $account);
	}

	/** @return MailSyncProfile Native-shaped probe with an isolated fixture. */
	private function profile(string $version, int $batch = 5000): MailSyncProfile {
		define('MCP_TEST_MAIL_INITIAL_BATCH', $batch);
		require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';
		require_once __DIR__ . '/../../../stubs/OCA/Mail/MailSyncStubs.php';
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		return new MailSyncProfile($apps, new MailVersionProfile($apps, static fn (): bool => true));
	}

	/** @return MailVersionProfile Version used for account admission. */
	private function version(string $version): MailVersionProfile {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		return new MailVersionProfile($apps, static fn (): bool => true);
	}

	/** @return array{MailSyncNative, Account, Mailbox, LoggerInterface, MailServices, ContainerInterface} Fixture.
	 */
	private function adapter(MailSyncProfile $profile): array {
		$services = $this->createMock(MailServices::class);
		$container = $this->createMock(ContainerInterface::class);
		$logger = new NullLogger();
		return [new MailSyncNative($services, $container, $logger, $profile), new Account(), new Mailbox(), $logger, $services, $container];
	}
}
