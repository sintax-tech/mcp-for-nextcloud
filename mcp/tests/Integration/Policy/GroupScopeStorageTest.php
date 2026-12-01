<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\Policy\{PolicyWriter, ScopeInactive};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeActivation, GroupScopeSource, GroupScopeWriter};
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey, PolicyStateMapper, ResourceScopeMapper};
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\{IGroupManager, Server};

/** Same native migration/storage proof in fresh and upgrade cells; no group policy activation is bypassed. */
final class GroupScopeStorageTest extends IntegrationTestCase {
	private string $gid = '';

	/** @return void Each case owns only its random GID and the user scope with identical bytes. */
	protected function setUp(): void {
		parent::setUp();
		$this->gid = 'mcp-it-group-scope-' . bin2hex(random_bytes(6));
	}

	/** @return void Remove only owned test rows and a native group this case created. */
	protected function tearDown(): void {
		$db = $this->official();
		while ($db->inTransaction()) { $db->rollBack(); }
		$group = Server::get(IGroupManager::class)->get($this->gid);
		if ($group !== null) { $group->delete(); }
		foreach ([GroupResourceScopeMapper::MODES_TABLE => ['group_key', IdentityKey::group($this->gid)],
			GroupResourceScopeMapper::ITEMS_TABLE => ['group_key', IdentityKey::group($this->gid)],
			ResourceScopeMapper::MODES_TABLE => ['user_key', IdentityKey::user($this->gid)],
			ResourceScopeMapper::ITEMS_TABLE => ['user_key', IdentityKey::user($this->gid)]] as $table => [$column, $key]) {
			if (!$db->tableExists($table)) { continue; }
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($key)))->executeStatement();
		}
		parent::tearDown();
	}

	/** @return void The actual package installer/upgrader has registered and applied the new empty schema. */
	public function testNativeInstallOrUpgradeAppliedThePackagedMigrationWithoutSeeds(): void {
		$db = $this->official();
		foreach ([GroupResourceScopeMapper::MODES_TABLE, GroupResourceScopeMapper::ITEMS_TABLE] as $table) {
			self::assertTrue($db->tableExists($table), $table);
			$qb = $db->getQueryBuilder();
			$result = $qb->select($qb->func()->count('*', 'n'))->from($table)->executeQuery();
			try { self::assertSame(0, (int)$result->fetchOne(), 'migration must not seed group restrictions'); }
			finally { $result->closeCursor(); }
		}
		$qb = $db->getQueryBuilder();
		$result = $qb->select('version')->from('migrations')->where($qb->expr()->eq('app', $qb->createNamedParameter('mcp')))->executeQuery();
		try { $versions = $result->fetchAll(); } finally { $result->closeCursor(); }
		self::assertContains('001500Date20261201000000', array_column($versions, 'version'));
		$source = (new \ReflectionClass(Version001500Date20261201000000::class))->getFileName();
		self::assertStringContainsString('/custom_apps/mcp/lib/Migration/', $source, 'migration comes from the installed package');
	}

	/** @return void Independent native sessions see only committed group rows, separate from the identical UID. */
	public function testGroupAndUserScopesCommitOrRollBackIndependently(): void {
		$writer = Server::get(PolicyWriter::class);
		$groups = Server::get(GroupResourceScopeMapper::class);
		$users = Server::get(ResourceScopeMapper::class);
		$other = new GroupResourceScopeMapper($this->openIndependentConnection());
		$change = function (bool $fail) use ($groups, $users): \Closure {
			return function ($snapshot, array $current) use ($fail, $groups, $users): bool {
				$revision = PolicyWriter::next($current['revision']);
				$groups->replace($this->gid, 'files', ['42', DecimalCounter::MAX], $revision);
				$groups->replace($this->gid, 'calendar', [], $revision);
				$users->replace($this->gid, 'files', ['7'], $revision);
				if ($fail) { throw new \RuntimeException('injected group scope rollback'); }
				return true;
			};
		};
		try { $writer->runInternal([], static fn () => null, $change(true)); self::fail('Failure swallowed'); }
		catch (\RuntimeException $e) { self::assertSame('injected group scope rollback', $e->getMessage()); }
		self::assertSame([], $other->forGroup($this->gid));
		self::assertNull($users->forModule($this->gid, 'files'));
		$saved = $writer->runInternal([], static fn () => null, $change(false));
		self::assertSame(['42', DecimalCounter::MAX], $other->forModule($this->gid, 'files')->items);
		self::assertSame($saved['revision'], $other->forModule($this->gid, 'files')->policyRev);
		self::assertSame([], $other->forModule($this->gid, 'calendar')->items);
		self::assertSame(['7'], $users->forModule($this->gid, 'files')['items']);
		self::assertSame([], $other->forGroup(strtoupper($this->gid)), 'exact bytes, independent of SQL collation');
		$writer->runInternal([], static fn () => null, function () use ($users): bool {
			return $users->removeUpTo($this->gid, DecimalCounter::MAX) !== [];
		});
		self::assertSame(['42', DecimalCounter::MAX], $other->forModule($this->gid, 'files')->items, 'account cleanup must not touch GID policy');
	}

	/** @return void Native group deletion/recreation keeps the exact GID's restriction, without a member copy. */
	public function testNativeGroupDeletionAndRecreationKeepTheRestriction(): void {
		$manager = Server::get(IGroupManager::class);
		$group = $manager->createGroup($this->gid);
		self::assertNotNull($group);
		$scopes = Server::get(GroupResourceScopeMapper::class);
		Server::get(PolicyWriter::class)->runInternal([], static fn () => null, function ($snapshot, array $current) use ($scopes): bool {
			$scopes->replace($this->gid, 'files', ['1'], PolicyWriter::next($current['revision']));
			return true;
		});
		self::assertTrue($group->delete());
		self::assertSame(['1'], $scopes->forModule($this->gid, 'files')->items);
		self::assertNotNull($manager->createGroup($this->gid));
		self::assertSame(['1'], (new GroupResourceScopeMapper($this->openIndependentConnection()))->forModule($this->gid, 'files')->items);
	}

	/** @return void Production opens only the reviewed group families; a native group restriction commits and undoes. */
	public function testTheShippedContainerKeepsReviewedGroupWritesOpen(): void {
		$writer = Server::get(PolicyWriter::class);
		$participant = (new \ReflectionProperty(PolicyWriter::class, 'groupScopeWriter'))->getValue($writer);
		self::assertInstanceOf(GroupScopeWriter::class, $participant);
		self::assertInstanceOf(GroupScopeSource::class, (new \ReflectionProperty(GroupScopeWriter::class, 'source'))->getValue($participant));
		$activation = Server::get(GroupScopeActivation::class);
		foreach (['files', 'calendar', 'tasks', 'deck'] as $module) { self::assertTrue($activation->isActive($module), $module); }
		foreach (['notes', 'mail', 'tables', 'talk'] as $module) {
			self::assertFalse($activation->isActive($module), $module);
			$before = Server::get(PolicyStateMapper::class)->state();
			try { $writer->setGroupResourceScope($before['revision'], 'admin', $this->gid, $module, []); self::fail('Closed family accepted: ' . $module); }
			catch (ScopeInactive) {}
			self::assertSame($before, Server::get(PolicyStateMapper::class)->state());
		}
		self::assertNotNull(Server::get(IGroupManager::class)->createGroup($this->gid));
		$before = Server::get(PolicyStateMapper::class)->state();
		$saved = $writer->setGroupResourceScope($before['revision'], 'admin', $this->gid, 'files', []);
		self::assertTrue($saved['changed']);
		self::assertNotSame($before['revision'], $saved['revision']);
		$other = new GroupResourceScopeMapper($this->openIndependentConnection());
		self::assertSame([], $other->forModule($this->gid, 'files')->items);
		self::assertSame($saved['revision'], $other->forModule($this->gid, 'files')->policyRev);
		$writer->restoreReceipt((string)$saved['receiptId'], $saved['revision'], 'admin');
		self::assertNull($other->forModule($this->gid, 'files'));
	}
}
