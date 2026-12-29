<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Access\Grants\NewsAvailability;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Excluding\Cards\{CardRuleConfig, CardRuleEnforcement};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Access\ResourceScope\FilesScope;
use OCA\Mcp\Access\Policy\{GroupSourceClassifier, GroupTrustObserver, LogsRoleReader, MembershipReader, PolicyResolver, PolicyUnavailable};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeActivation, GroupScopeReader, GroupScopeSource, GroupScopeWriter};
use OCA\Mcp\Db\{GroupGrantsMapper, GroupLifeMapper, GroupResourceScopeMapper};
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\{IAppConfig, IGroupManager};
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Operation snapshots must apply group restrictions independently of the source of grants. */
final class GroupScopeOperationTest extends TestCase {
	private ScopeFixture $fx;
	private GroupResourceScopeMapper $scopes;
	private IGroupManager $manager;
	private GroupScopeWriter $commands;
	/** @var array<string,list<string>> Live directory state, never copied into user policy. */
	private array $members = ['team' => ['alice'], 'nested' => ['alice']];
	/** @var list<\OCP\GroupInterface> Registered native sources. */
	private array $backends = [];

	/** @return void Use the packaged migration and the existing real policy fixture. */
	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		$schema = new Schema();
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
		$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
		(new Version001500Date20261201000000())->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		foreach ($schema->toSql(new SQLitePlatform()) as $sql) { $this->fx->database->dbal->executeStatement($sql); }
		$this->scopes = new GroupResourceScopeMapper($this->fx->db);
		$this->backends = [new ArrayGroupBackend(fn () => $this->members, 'LDAP')];
		$this->manager = $this->createMock(IGroupManager::class);
		$this->manager->method('getBackends')->willReturnCallback(fn () => $this->backends);
		$this->commands = new GroupScopeWriter($this->fx->writer(), $this->scopes, new GroupScopeSource($this->manager), new GroupScopeActivation(['files' => true, 'calendar' => true, 'tasks' => true, 'deck' => true]));
	}

	/** @return PolicyResolver Fresh native membership and group scope reads inside the policy revision window. */
	private function resolver(): PolicyResolver {
		$writer = $this->fx->writer();
		$life = new GroupLifeMapper($this->fx->db);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$logs = $this->createMock(LogsRoleReader::class);
		$logs->method('read')->willReturn(['available' => true, 'permitted' => true]);
		return new PolicyResolver($this->fx->state, $writer, $this->fx->config->mock($this),
			$this->createMock(IUserConfig::class), $this->createMock(IAppConfig::class), $this->fx->userManager(),
			new MembershipReader($this->manager), new GroupSourceClassifier($this->manager),
			new GroupGrantsMapper($this->fx->db), $life,
			new GroupTrustObserver($this->fx->db, $writer, $life, $this->createMock(LoggerInterface::class)),
			$apps, $logs, $this->fx->scopes, new GroupScopeReader($this->scopes, new GroupScopeSource($this->manager)), new \OCA\Mcp\Access\Policy\ModuleCapabilityReasons($this->createStub(NewsAvailability::class), $this->createStub(ActivityAvailability::class), $this->createStub(\OCA\Mcp\Access\Grants\TablesAvailability::class), $this->createStub(\OCA\Mcp\Access\Grants\FormsAvailability::class)));
	}

	/**
	 * @param string $gid Exact GID.
	 * @param list<string>|null $items Restriction or explicit removal.
	 * @param string $module Family.
	 * @return void
	 */
	private function save(string $gid, ?array $items, string $module = 'files'): void {
		$this->commands->setGroupResourceScope($this->fx->revision(), 'root', $gid, $module, $items);
	}

	/** @return void Different ancestor selections must compose predicates, never intersect raw IDs. */
	public function testEveryGroupMustAdmitTheSameResourceChain(): void {
		$this->save('team', [$this->fx->projects]);
		$this->save('nested', [$this->fx->file]);
		$context = $this->resolver()->begin('alice');
		try {
			self::assertTrue($context->scope()->allows('files', [$this->fx->file, $this->fx->projects]));
			self::assertFalse($context->scope()->allows('files', [$this->fx->projects]));
			self::assertFalse($context->scope()->allows('files', [$this->fx->archive]));
		} finally { $context->close(); }
	}

	/** @return void A missing group mode is neutral; an explicit empty group mode denies. */
	public function testAbsentAndEmptyHaveDifferentMeanings(): void {
		$resolver = $this->resolver();
		$context = $resolver->begin('alice');
		try { self::assertTrue($context->scope()->allows('files', [$this->fx->archive])); }
		finally { $context->close(); }
		$this->save('team', []);
		$context = $resolver->begin('alice');
		try { self::assertFalse($context->scope()->allows('files', [$this->fx->archive])); }
		finally { $context->close(); }
	}

	/** @return void Group saves use no UID invalidation list; the next snapshot still sees the new revision. */
	public function testAGroupSaveReplacesTheNextSnapshotWithoutAUserInvalidation(): void {
		$this->save('team', [$this->fx->projects]);
		$resolver = $this->resolver();
		$before = $resolver->begin('alice');
		$this->save('team', [$this->fx->archive]);
		try {
			self::assertTrue($before->scope()->allows('files', [$this->fx->projects]));
			self::assertFalse($before->scope()->allows('files', [$this->fx->archive]));
		} finally { $before->close(); }
		$after = $resolver->begin('alice');
		try {
			self::assertSame($this->fx->revision(), $after->revision);
			self::assertFalse($after->scope()->allows('files', [$this->fx->projects]));
			self::assertTrue($after->scope()->allows('files', [$this->fx->archive]));
		} finally { $after->close(); }
	}

	/** @return void The same resolver reads native membership again after removal and re-creation of a GID. */
	public function testMembershipChangesApplyWithoutMaterializingMembers(): void {
		$this->save('team', []);
		$resolver = $this->resolver();
		foreach ([false, true, false] as $allowed) {
			$this->members['team'] = $allowed ? [] : ['alice'];
			$context = $resolver->begin('alice');
			try { self::assertSame($allowed, $context->scope()->allows('files', [$this->fx->projects])); }
			finally { $context->close(); }
		}
		self::assertNull($this->fx->scopes->forModule('alice', 'files'));
	}

	/** @return void FilesScope must evaluate every predicate, including its roots and reference consumers. */
	public function testFilesScopeDoesNotUnionTheSelectedFolders(): void {
		$parent = $this->fx->projects;
		$child = (string)$this->fx->tree->addFolder('/alice/files/Projects/Nested');
		$this->fx->tree->addFile('/alice/files/Projects/Nested/allowed.txt', 'allowed');
		$this->fx->tree->addFile('/alice/files/Projects/outside.txt', 'outside');
		$this->save('team', [$parent]);
		$this->save('nested', [$child]);
		$writer = $this->fx->writer();
		$policy = new GrantPolicy($this->fx->config->mock($this), $this->createMock(IUserConfig::class), $writer, $this->resolver());
		$scope = new FilesScope($policy, $this->fx->guard, $this->fx->tree->filesystemRoot());
		$policy->within('alice', function () use ($scope, $child): void {
			self::assertTrue($scope->allows('alice', $this->fx->tree->node('/alice/files/Projects/Nested/allowed.txt')));
			self::assertFalse($scope->allows('alice', $this->fx->tree->node('/alice/files/Projects/outside.txt')));
			self::assertSame([$child], array_map(static fn ($node): string => (string)$node->getId(), $scope->roots('alice', $this->fx->tree->rootFolder())));
		});
		$this->save('nested', []);
		self::assertFalse($scope->allows('alice', $this->fx->tree->node('/alice/files/Projects/Nested/allowed.txt')), 'next operation observes the group save without UID invalidation');
	}

	/** @return void Duplicate GIDs from native sources cannot become unrestricted membership. */
	public function testAnAmbiguousGroupSourceFailsClosed(): void {
		$this->save('team', []);
		$this->backends[] = new ArrayGroupBackend(fn () => $this->members, 'Database');
		$this->expectException(PolicyUnavailable::class);
		$context = $this->resolver()->begin('alice');
		try { $context->scope()->allows('files', [$this->fx->projects]); }
		finally { $context->close(); }
	}
	/** @return void Database/LDAP restrictions never replace a missing operation grant with an allow. */
	public function testLdapCanRestrictButCannotGrantAnOperation(): void {
		$this->fx->config->app['mcp']['service_enabled'] = '1';
		$this->fx->config->user['alice']['mcp']['eligible'] = '1';
		$this->fx->config->user['alice']['mcp']['connected'] = '1';
		$this->save('team', [$this->fx->projects]);
		$context = $this->resolver()->begin('alice');
		try {
			self::assertFalse($context->granted('files', 'edit')->allowed);
			self::assertSame('grant', $context->resolveEffective('files', 'edit', [$this->fx->projects])->blockingGate);
			self::assertFalse($context->resolveEffective('files', 'read', [$this->fx->archive])->allowed);
		} finally { $context->close(); }
	}

	/** @return void Exact-resource families intersect independently, without inheriting a Files restriction. */
	public function testCalendarAndTasksKeepSeparateConjunctions(): void {
		$this->save('team', ['11', '12'], 'calendar');
		$this->save('nested', ['12', '13'], 'calendar');
		$this->save('team', [], 'tasks');
		$context = $this->resolver()->begin('alice');
		try {
			self::assertTrue($context->scope()->allows('calendar', ['12']));
			self::assertFalse($context->scope()->allows('calendar', ['11']));
			self::assertSame(['12'], $context->scope()->resolution('calendar')->items);
			self::assertFalse($context->scope()->allows('tasks', ['12']));
			self::assertTrue($context->scope()->allows('files', [$this->fx->archive]));
		} finally { $context->close(); }
	}

	/** @return void An individual allow-list cannot widen a disjoint group allow-list. */
	public function testIndividualAndGroupSelectionsBothApply(): void {
		$this->save('team', [$this->fx->projects]);
		$this->fx->writer()->setResourceScope($this->fx->revision(), 'root', 'alice', 'files', [$this->fx->archive]);
		$context = $this->resolver()->begin('alice');
		try {
			self::assertFalse($context->scope()->allows('files', [$this->fx->projects]));
			self::assertFalse($context->scope()->allows('files', [$this->fx->archive]));
		} finally { $context->close(); }
	}

	/** @return void Deleting/recreating a GID preserves its stored restriction without touching user scopes. */
	public function testARecreatedGroupInheritsItsRestriction(): void {
		$this->save('team', []);
		$resolver = $this->resolver();
		unset($this->members['team']);
		$context = $resolver->begin('alice');
		try { self::assertTrue($context->scope()->allows('files', [$this->fx->projects])); }
		finally { $context->close(); }
		$this->members['team'] = ['alice'];
		$context = $resolver->begin('alice');
		try { self::assertFalse($context->scope()->allows('files', [$this->fx->projects])); }
		finally { $context->close(); }
		self::assertSame([], $this->scopes->forModule('team', 'files')->items);
	}

	/** @return void A backend failure cannot masquerade as an empty, permissive membership. */
	public function testMembershipBackendFailureIsUnavailable(): void {
		$backend = $this->createMock(\OCP\GroupInterface::class);
		$backend->method('getUserGroups')->willThrowException(new \RuntimeException('directory unavailable'));
		$this->backends = [$backend];
		$this->expectException(PolicyUnavailable::class);
		$this->resolver()->begin('alice');
	}

	/** @return void A group save during assembly cannot pair older rows with a newer revision. */
	public function testAGroupSaveDuringAssemblyRebuildsTheSnapshot(): void {
		$this->save('team', [$this->fx->projects]);
		$saved = false;
		$this->backends = [new ArrayGroupBackend(fn () => $this->members, 'LDAP', function () use (&$saved): void {
			if (!$saved) { $saved = true; $this->save('team', [$this->fx->archive]); }
		})];
		$context = $this->resolver()->begin('alice');
		try {
			self::assertSame($this->fx->revision(), $context->revision);
			self::assertFalse($context->scope()->allows('files', [$this->fx->projects]));
			self::assertTrue($context->scope()->allows('files', [$this->fx->archive]));
		} finally { $context->close(); }
	}

	/** @return void A broad root in one group cannot bypass another group in listings or DAV protection. */
	public function testRootSelectionAndProtectionStillRequireEveryGroup(): void {
		$root = $this->fx->tree->rootFolder();
		$this->save('team', [(string)$root->getId()]);
		$this->save('nested', [$this->fx->projects]);
		$policy = new GrantPolicy($this->fx->config->mock($this), $this->createMock(IUserConfig::class), $this->fx->writer(), $this->resolver());
		$scope = new FilesScope($policy, $this->fx->guard, $this->fx->tree->filesystemRoot());
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(false);
		$protection = new \OCA\Mcp\Access\ResourceScope\EffectiveProtection($this->fx->guard, $scope,
			new \OCA\Mcp\Access\Guests\ExternalStorageReading($apps, $this->createMock(\OCA\Mcp\Access\Guests\NativeGuests::class)),
			new \OCA\Mcp\Access\ResourceScope\ProtectionScopeSnapshots($scope, $this->fx->state));
		self::assertSame([$this->fx->projects], array_map(static fn ($node): string => (string)$node->getId(), $scope->roots('alice', $root)));
		self::assertSame('excluded', $protection->of('alice', $this->fx->tree->node('/alice/files/Archive')));
		self::assertSame('reachable', $protection->of('alice', $this->fx->tree->node('/alice/files/Projects')));
		$this->save('nested', []);
		self::assertSame('excluded', $protection->of('alice', $this->fx->tree->node('/alice/files/Projects')), 'no cached UID answer survives a group revision');
	}

	/** @return void Inconsistent storage becomes unavailable, never an absent group mode. */
	public function testCorruptGroupRowsFailClosed(): void {
		$this->save('team', [$this->fx->projects]);
		$this->fx->database->dbal->executeStatement("UPDATE mcp_group_scope_items SET resource_key = 'corrupt'");
		$context = $this->resolver()->begin('alice');
		$this->expectException(PolicyUnavailable::class);
		try { $context->scope()->allows('files', [$this->fx->projects]); }
		finally { $context->close(); }
	}

	/** @return void Deck decorators consume exact board intersections through the unchanged BoardScope facade. */
	public function testDeckBoardScopeUsesEveryGroupSelection(): void {
		$this->save('team', ['11', '12'], 'deck');
		$this->save('nested', ['12', '13'], 'deck');
		$policy = new GrantPolicy($this->fx->config->mock($this), $this->createMock(IUserConfig::class), $this->fx->writer(), $this->resolver());
		$scope = new \OCA\Mcp\Modules\Deck\Checking\BoardScope($policy, new NoCollectionExclusions(),
			new CardRuleEnforcement(new CardRuleConfig($this->createMock(IAppConfig::class))));
		$policy->within('alice', function () use ($scope): void {
			self::assertTrue($scope->restricted('alice'));
			self::assertTrue($scope->allows('alice', 12));
			self::assertFalse($scope->allows('alice', 11));
			self::assertFalse($scope->allows('alice', 13));
			self::assertSame([12], $scope->filter('alice', [11, 12, 13], static fn (int $id): int => $id));
		});
		$this->save('nested', [], 'deck');
		self::assertSame([], $scope->filter('alice', [11, 12, 13], static fn (int $id): int => $id));
	}

}
