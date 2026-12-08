<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Access\Policy\{PolicyConflict, ReceiptNotFound, ScopeInactive};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeActivation, GroupScopeReceipts, GroupScopeSource, GroupScopeWriter};
use OCA\Mcp\Db\{GroupResourceScopeMapper, PolicyEventsMapper};
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\ISchemaWrapper;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Group commands and typed receipts over the real policy transaction, revision and outbox. */
final class GroupScopeCommandsTest extends TestCase {
	private ScopeFixture $fx;
	private GroupResourceScopeMapper $scopes;
	private GroupScopeWriter $writer;
	private GroupScopeReceipts $receipts;
	/** @var array<string,list<string>> Fresh native directory state. */
	private array $groups = ['alice' => ['bob']];

	/** @return void Add the group migration to the existing policy fixture, without changing that fixture. */
	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		$schema = new Schema();
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
		$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
		(new Version001500Date20261201000000())->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		foreach ($schema->toSql(new SQLitePlatform()) as $sql) { $this->fx->database->dbal->executeStatement($sql); }
		$this->scopes = new GroupResourceScopeMapper($this->fx->db);
		$this->writer = $this->commands(true);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->fx->now);
		$this->receipts = new GroupScopeReceipts($this->fx->events, $time, $this->writer);
	}

	/** @param bool $active Test-only activation. @return GroupScopeWriter A participant in the real engine. */
	private function commands(bool $active): GroupScopeWriter {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn () => $this->groups, 'LDAP', function (): void {
			self::assertFalse($this->fx->db->inTransaction(), 'directory I/O must stay outside the mutex');
		})]);
		return new GroupScopeWriter($this->fx->writer(), $this->scopes, new GroupScopeSource($groups), new GroupScopeActivation($active ? ['files' => true] : []));
	}

	/** @return void An explicitly closed barrier still refuses writes; retain the historical test identity. */
	public function testTheShippedGroupBarrierIsClosed(): void {
		$revision = $this->fx->revision(); $events = $this->fx->eventRows();
		foreach ([null, [], ['1']] as $items) {
			try { $this->commands(false)->setGroupResourceScope($revision, 'root', 'alice', 'files', $items); self::fail('Closed group scope accepted'); }
			catch (ScopeInactive) {}
		}
		self::assertSame($revision, $this->fx->revision());
		self::assertSame($events, $this->fx->eventRows());
		self::assertNull($this->scopes->forModule('alice', 'files'));
	}

	/** @return void Only the four integrated group families ship enabled with the complete admin flow. */
	public function testTheShippedGroupFamiliesAreExactlyTheFourIntegratedFamilies(): void {
		self::assertSame(['files' => true, 'calendar' => true, 'tasks' => true, 'deck' => true], GroupScopeActivation::MODULES);
		foreach (['files', 'calendar', 'tasks', 'deck'] as $module) {
			self::assertTrue((new GroupScopeActivation())->isActive($module));
		}
		foreach (['mail', 'tables', 'talk', 'notes', 'unknown'] as $module) {
			self::assertFalse((new GroupScopeActivation())->isActive($module));
		}
	}

	/** @return void LDAP may restrict without creating a user scope, grant, lifecycle or auth epoch change. */
	public function testAGroupSaveHasATypedReceiptAndDoesNotWriteTheSameNamedUser(): void {
		$before = $this->fx->state->state()['auth_epoch'];
		$result = $this->writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', ['20', '10', '20']);
		self::assertTrue($result['changed']);
		self::assertSame(['10', '20'], $this->scopes->forModule('alice', 'files')->items);
		self::assertNull($this->fx->scopes->forModule('alice', 'files'));
		self::assertSame($before, $this->fx->state->state()['auth_epoch']);
		$events = $this->fx->eventRows();
		$receipt = $this->fx->events->find($result['receiptId'])['payload'];
		self::assertSame('group_scope.update', $receipt['action']);
		self::assertSame([['gid' => 'alice', 'module' => 'files', 'before' => null, 'after' => ['10', '20']]], $receipt['changes']);
		self::assertSame([PolicyEventsMapper::KIND_RECEIPT, PolicyEventsMapper::KIND_AUDIT], array_column($events, 'kind'));
		foreach (['mcp_group_grants', 'mcp_group_life'] as $table) {
			self::assertSame(0, (int)$this->fx->database->dbal->fetchOne('SELECT COUNT(*) FROM ' . $table));
		}
	}

	/** @return void The same set commits nothing; a stale page cannot replace it. */
	public function testNoopAndStaleRevisionPreserveTheStoredSet(): void {
		$old = $this->fx->revision();
		$first = $this->writer->setGroupResourceScope($old, 'root', 'alice', 'files', ['1']);
		$events = $this->fx->eventRows();
		$result = $this->writer->setGroupResourceScope($first['revision'], 'root', 'alice', 'files', ['1', '1']);
		self::assertFalse($result['changed']); self::assertNull($result['receiptId']);
		self::assertSame($events, $this->fx->eventRows());
		try { $this->writer->setGroupResourceScope($old, 'root', 'alice', 'files', []); self::fail('Stale command accepted'); }
		catch (PolicyConflict) {}
		self::assertSame(['1'], $this->scopes->forModule('alice', 'files')->items);
	}

	/** @return void Own fresh receipts restore absence or an empty set, without creating a UID policy. */
	public function testUndoRestoresTheGroupPresenceStateAndRejectsAnotherActor(): void {
		$first = $this->writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', []);
		try { $this->receipts->restore($first['receiptId'], $first['revision'], 'bob'); self::fail('Foreign receipt accepted'); }
		catch (ReceiptNotFound) {}
		$undo = $this->receipts->restore($first['receiptId'], $first['revision'], 'root');
		self::assertSame(1, $undo['changed']);
		self::assertNull($this->scopes->forModule('alice', 'files'));
		$second = $this->writer->setGroupResourceScope($undo['revision'], 'root', 'alice', 'files', []);
		$third = $this->writer->setGroupResourceScope($second['revision'], 'root', 'alice', 'files', ['1']);
		$this->receipts->restore($third['receiptId'], $third['revision'], 'root');
		self::assertSame([], $this->scopes->forModule('alice', 'files')->items);
		self::assertNull($this->fx->scopes->forModule('alice', 'files'));
	}

	/** @return void Removing and recreating the directory object does not delete its persisted restriction. */
	public function testGroupRecreationKeepsTheRestrictionAndExplicitRemovalIsPossible(): void {
		$this->writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', ['1']);
		unset($this->groups['alice']);
		self::assertSame(['1'], $this->scopes->forModule('alice', 'files')->items);
		$this->groups['alice'] = ['root'];
		self::assertSame(['1'], $this->scopes->forModule('alice', 'files')->items);
		unset($this->groups['alice']);
		$this->writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', null);
		self::assertNull($this->scopes->forModule('alice', 'files'));
	}

	/** @return void The shipped facade uses its own participant and dispatches only an actor's group receipt. */
	public function testTheFacadeDispatchesGroupUndoWithoutTreatingTheGidAsAUser(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn () => $this->groups)]);
		$writer = $this->fx->writer(groupManager: $groups, groupActivation: new GroupScopeActivation(['files' => true]));
		$result = $writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', []);
		self::assertSame([], $writer->receiptUsers($result['receiptId'], 'root'));
		self::assertNull($writer->receiptUsers($result['receiptId'], 'bob'));
		$undo = $writer->restoreReceipt($result['receiptId'], $result['revision'], 'root');
		self::assertSame(1, $undo['changed']);
		self::assertNull($this->scopes->forModule('alice', 'files'));
		self::assertNull($this->fx->scopes->forModule('alice', 'files'));
	}

	/** @return void The actual grant lifecycle purges grants on deletion but leaves a recreated GID restricted. */
	public function testGrantLifecycleDeletionAndCreationNeverPurgeGroupScopes(): void {
		$this->writer->setGroupResourceScope($this->fx->revision(), 'root', 'alice', 'files', ['1']);
		$writer = $this->fx->writer();
		$life = new \OCA\Mcp\Db\GroupLifeMapper($this->fx->db);
		$grants = new \OCA\Mcp\Db\GroupGrantsMapper($this->fx->db);
		$gen = str_repeat('a', 32);
		$writer->runInternal([], static fn () => null, function () use ($life, $grants, $gen): bool {
			$life->put('alice', \OCA\Mcp\Db\GroupLifeMapper::ACTIVE, $gen, $this->fx->revision());
			$grants->replaceGroup('alice', ['files' => ['read']]);
			return true;
		});
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn () => $this->groups)]);
		$lifecycle = new \OCA\Mcp\Access\Policy\GroupLifecycle($writer, $life, $grants,
			new \OCA\Mcp\Access\Policy\GroupSourceClassifier($groups), new \Psr\Log\NullLogger(), $this->createMock(\OCP\IAppConfig::class));
		self::assertTrue($lifecycle->deleted('alice', $gen));
		self::assertNull($life->get('alice'));
		self::assertSame([], $grants->forGroups(['alice'])[0]['grants']);
		$lifecycle->created('alice', $this->fx->revision());
		self::assertSame(['1'], $this->scopes->forModule('alice', 'files')->items);
	}
}
