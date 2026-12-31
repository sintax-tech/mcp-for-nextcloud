<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\Migration\GrantFoldMembership;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Policy\{GroupTrustObserver, LogsRoleReader, MembershipReader, PolicyResolver};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeReader, GroupScopeSource};
use OCA\Mcp\Db\{GroupResourceScopeMapper, ResourceScopeMapper};
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\NullLogger;
use OCA\Mcp\Access\Policy\GroupSourceClassifier;
use OCA\Mcp\Access\Policy\PolicyEventProcessor;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\GroupGrantRows;
use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Db\GroupLifeMapper;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Migration\Version001100Date20261014000000;
use OCA\Mcp\Migration\Version001100Date20261015000000;
use OCA\Mcp\Migration\Version001100Date20261015010000;
use OCA\Mcp\Migration\Version001100Date20261015020000;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * The production fold runner over the production policy writer: group rows and the policy state in SQLite, user and
 * app values in the in-memory config every policy test uses, so a fold is checked against stored 1.5.0 policies.
 */
final class GrantFoldRig {
	public SqliteDatabase $database;
	public IDBConnection $db;
	public InMemoryConfig $data;
	public IConfig $config;
	public IAppConfig $appConfig;
	public IUserConfig $userConfig;
	public PolicyStateMapper $state;
	public GrantFoldRunner $runner;
	public ReviewNoticeStore $notices;
	public PolicyWriter $writer;
	/** @var array<string, list<string>> members by group, as the native backends answer */
	public array $members = [];
	/** @var list<string> groups served by a backend that may not grant */
	public array $untrusted = [];
	/** @var list<array{string, ?ValueType, bool}> Keys, types and transaction state of bulk config reads. */
	public array $bulkReads = [];
	/** @var list<string> Exact cache owners invalidated by the policy writer. */
	public array $cleared = [];
	/** @var ?\Closure Hook for a change during external preparation. */
	public ?\Closure $onGroupRead = null;
	/** @var array<string, array<string, mixed>> Values the stored type would coerce, by uid and key. */
	public array $typed = [];

	/** @param TestCase $test the test that owns the doubles */
	public function __construct(TestCase $test) {
		$mock = static fn (string $class) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$this->database = new SqliteDatabase($test, [new Version001100Date20261014000000(),
			new Version001100Date20261015000000($mock(IDBConnection::class)),
			new Version001100Date20261015010000(), new Version001100Date20261015020000(), new Version001500Date20261201000000()]);
		$this->db = $this->database->connection();
		(new Version001100Date20261015000000($this->db))->postSchemaChange($mock(IOutput::class), fn () => null, []);
		$this->state = new PolicyStateMapper($this->db);
		$this->data = new InMemoryConfig();
		$this->data->installedGrantFolds = false;
		$this->config = $this->data->mock($test);
		$this->appConfig = $this->data->appConfig($test);
		$this->userConfig = $userConfig = $mock(IUserConfig::class);
		$userConfig->method('getValuesByUsers')->willReturnCallback(function (string $app, string $key, ?ValueType $type = null): array {
			$this->bulkReads[] = [$key, $type, $this->db->inTransaction()];
			$out = [];
			foreach ($this->data->user as $uid => $apps) {
				if (isset($apps[$app][$key])) {
					$out[$uid] = $type === ValueType::MIXED ? $apps[$app][$key] : ($this->typed[$uid][$key] ?? $apps[$app][$key]);
				}
			}
			return $out;
		});
		$userConfig->method('clearCache')->willReturnCallback(function (string $uid): void {
			$this->cleared[] = $uid;
		});
		$authUsers = $mock(\OCA\Mcp\Db\AuthUsersMapper::class);
		$this->writer = $writer = new PolicyWriter($this->db, $this->state, $mock(PolicyEventsMapper::class), $this->config, $userConfig,
			$this->appConfig, $mock(\OCP\IUserManager::class), $mock(\OCP\AppFramework\Utility\ITimeFactory::class), $authUsers,
			$mock(\OCA\Mcp\Db\RecheckMapper::class), $mock(PolicyEventProcessor::class), new GroupGrantsMapper($this->db),
			new \OCA\Mcp\Db\GroupLifeMapper($this->db), new \OCA\Mcp\Access\Policy\Credentials\CredentialHolders(new \OCA\Mcp\OAuth\Storage\OAuthStore($this->db), $authUsers));
		$this->notices = new ReviewNoticeStore($this->appConfig, $writer);
		$sources = $mock(GroupSourceClassifier::class);
		$sources->method('trustedMembersReader')->willReturnCallback(function (string $gid): ?\Closure {
			Assert::assertFalse($this->db->inTransaction(), 'the directory is classified outside the policy transaction');
			if ($this->onGroupRead !== null) {
				($this->onGroupRead)();
			}
			if (in_array($gid, $this->untrusted, true)) {
				return null;
			}
			return function () use ($gid): array {
				$out = [];
				foreach ($this->members[$gid] ?? [] as $uid) {
					$out[hash('sha256', $uid)] = $uid;
				}
				return $out;
			};
		});
		$this->runner = new GrantFoldRunner($writer, $this->config, $userConfig, new GroupGrantsMapper($this->db),
			new GroupGrantRows($this->db), new GroupLifeMapper($this->db), new GrantFoldMembership($sources), $this->notices);
	}

	/**
	 * @param GrantFoldGate $gate the registered folds under test
	 * @param TestCase $test the test that owns the doubles
	 * @return PolicyResolver production operation resolution for the fixture users
	 */
	public function resolver(GrantFoldGate $gate, TestCase $test): PolicyResolver {
		$mock = static fn (string $class) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$users = $mock(IUserManager::class);
		$users->method('get')->willReturnCallback(static function (string $uid) use ($mock): IUser {
			$user = $mock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn(true);
			return $user;
		});
		$groups = $mock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn (): array => $this->members)]);
		$apps = $mock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturn('99.0.0');
		$logs = $mock(LogsRoleReader::class);
		$logs->method('read')->willReturn(['available' => false, 'permitted' => false]);
		$life = new GroupLifeMapper($this->db);
		return new PolicyResolver($this->state, $this->writer, $this->config, $this->userConfig,
			$this->appConfig, $users, new MembershipReader($groups), new GroupSourceClassifier($groups),
			new GroupGrantsMapper($this->db), $life, new GroupTrustObserver($this->db, $this->writer, $life, new NullLogger()),
			$apps, $logs, new ResourceScopeMapper($this->db),
			new GroupScopeReader(new GroupResourceScopeMapper($this->db), new GroupScopeSource($groups)), new \OCA\Mcp\Access\Policy\ModuleCapabilityReasons($mock(NewsAvailability::class), $mock(ActivityAvailability::class), $mock(\OCA\Mcp\Access\Grants\TablesAvailability::class), $mock(\OCA\Mcp\Access\Grants\FormsAvailability::class)), $gate);
	}

	/**
	 * @param array<string, list<string>> $grants stored rows by module, known or not
	 * @param list<string> $members the members the native backend answers
	 * @param string $state lifecycle of the group
	 * @return void
	 */
	public function group(string $gid, array $grants, array $members = [], string $state = 'active'): void {
		InMemoryConfig::storeGroupPolicy($this->database, $gid, $grants, $state);
		$this->members[$gid] = $members;
	}

	/** @return array<string, list<string>> every stored row of the group by module, known or not, sorted */
	public function rows(string $gid): array {
		$out = [];
		foreach ($this->database->dbal->fetchAllAssociative('SELECT module, operation FROM mcp_group_grants WHERE group_id = ?', [$gid]) as $row) {
			$out[$row['module']][] = $row['operation'];
		}
		ksort($out);
		foreach ($out as &$operations) {
			sort($operations);
		}
		return $out;
	}

	/** @return array<string, string> stored individual values of the user in the app, by key */
	public function values(string $uid): array {
		$values = $this->data->user[$uid]['mcp'] ?? [];
		ksort($values);
		return $values;
	}

	/** @return string the policy revision */
	public function revision(): string {
		return $this->state->state()['revision'];
	}
}
