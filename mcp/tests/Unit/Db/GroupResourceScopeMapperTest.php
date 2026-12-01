<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Db;

use Closure;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScope;
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey, ResourceScopeMapper};
use OCA\Mcp\Migration\{Version001100Date20261015020000, Version001500Date20261201000000};
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real storage tests: group identities, presence semantics and corrupt rows never widen access. */
final class GroupResourceScopeMapperTest extends TestCase {
	private SqliteDatabase $database;
	private GroupResourceScopeMapper $mapper;

	/** @return void Install both independent subject stores. */
	protected function setUp(): void {
		$this->database = new SqliteDatabase($this, [new Version001100Date20261015020000(), new Version001500Date20261201000000()]);
		$this->mapper = new GroupResourceScopeMapper($this->database->connection());
	}

	/** @template T @param Closure():T $work Atomic local work. @return T Its result. */
	private function transaction(Closure $work): mixed {
		$db = $this->database->connection();
		$db->beginTransaction();
		try { $result = $work(); $db->commit(); return $result; }
		catch (\Throwable $e) { $db->rollBack(); throw $e; }
	}

	/** @return array<string,list<array>> Exact rows, without any normalization of identifiers. */
	private function rows(): array {
		$result = [];
		foreach ([GroupResourceScopeMapper::MODES_TABLE, GroupResourceScopeMapper::ITEMS_TABLE] as $table) {
			$result[$table] = $this->database->dbal->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY 1,2');
		}
		return $result;
	}

	/** @return void Missing, empty and removed restrictions are distinct, without read-side materialization. */
	public function testPresenceAndAnExplicitEmptyListAreDifferent(): void {
		self::assertNull($this->mapper->forModule('team', 'files'));
		self::assertSame([], $this->mapper->forGroup('team'));
		$this->transaction(fn () => $this->mapper->replace('team', 'files', [], '1'));
		self::assertSame([], $this->mapper->forModule('team', 'files')->items);
		self::assertSame('1', $this->mapper->forModule('team', 'files')->policyRev);
		$this->transaction(fn () => $this->mapper->replace('team', 'files', null, '2'));
		self::assertNull($this->mapper->forModule('team', 'files'));
		self::assertSame([GroupResourceScopeMapper::MODES_TABLE => [], GroupResourceScopeMapper::ITEMS_TABLE => []], $this->rows());
	}

	/** @return void The identical literal UID/GID has two unrelated stores and cleanup policies. */
	public function testGroupAndUserWithTheSameIdNeverShareRows(): void {
		$users = new ResourceScopeMapper($this->database->connection());
		$this->transaction(function () use ($users): void {
			$users->replace('007', 'files', ['10'], '1');
			$this->mapper->replace('007', 'files', ['20'], '2');
		});
		self::assertNotSame(IdentityKey::user('007'), IdentityKey::group('007'));
		self::assertSame(['20'], $this->mapper->forModule('007', 'files')->items);
		self::assertSame(['10'], $users->forModule('007', 'files')['items']);
		$this->transaction(fn () => $users->removeUpTo('007', '9'));
		self::assertSame(['20'], $this->mapper->forModule('007', 'files')->items);
		self::assertNull($this->mapper->forModule('7', 'files'));
	}

	/** @return void Original group bytes, family namespaces and revisions survive a storage round trip. */
	public function testCaseUnicodeAndModuleIdentitiesRemainIndependent(): void {
		$this->transaction(function (): void {
			$this->mapper->replace('Équipe', 'files', ['9', '120'], '7');
			$this->mapper->replace('Équipe', 'calendar', ['9'], '8');
			$this->mapper->replace('équipe', 'files', [], '9');
		});
		self::assertSame(['calendar', 'files'], array_keys($this->mapper->forGroup('Équipe')));
		self::assertSame('Équipe', $this->mapper->forModule('Équipe', 'files')->groupId);
		self::assertSame(['9', '120'], $this->mapper->forModule('Équipe', 'files')->items);
		self::assertSame([], $this->mapper->forModule('équipe', 'files')->items);
		self::assertNull($this->mapper->forModule('Equipe', 'files'));
		$rows = $this->rows()[GroupResourceScopeMapper::ITEMS_TABLE];
		self::assertContains(IdentityKey::resource('calendar', '9'), array_column($rows, 'resource_key'));
		self::assertContains(IdentityKey::resource('files', '9'), array_column($rows, 'resource_key'));
	}

	/** @return iterable<string,array{array}> Invalid canonical item sets, rather than silently repaired storage. */
	public static function invalidItems(): iterable {
		foreach ([['01'], ['0'], [1], ['2', '1'], ['1', '1'], ['name'], ['a' => '1'], array_map('strval', range(1, 201))] as $i => $items) {
			yield (string)$i => [$items];
		}
	}

	/** @param array $items Invalid set. @return void The old rows survive every refused replacement. */
	#[DataProvider('invalidItems')]
	public function testInvalidItemsDoNotReplaceTheStoredRestriction(array $items): void {
		$this->transaction(fn () => $this->mapper->replace('team', 'files', ['3'], '1'));
		$before = $this->rows();
		try { $this->transaction(fn () => $this->mapper->replace('team', 'files', $items, '2')); self::fail('Invalid set accepted'); }
		catch (\InvalidArgumentException) { self::assertSame($before, $this->rows()); }
	}

	/** @return void A colliding GID makes all reads and writes unavailable before deleting anything. */
	public function testACollidingIdentityCannotBeReadOrOverwritten(): void {
		$this->transaction(fn () => $this->mapper->replace('team', 'files', ['3'], '1'));
		$this->database->dbal->executeStatement('UPDATE ' . GroupResourceScopeMapper::MODES_TABLE . ' SET group_id = ?', ['Team']);
		$before = $this->rows();
		foreach ([fn () => $this->mapper->forGroup('team'), fn () => $this->mapper->forModule('team', 'files'),
			fn () => $this->transaction(fn () => $this->mapper->replace('team', 'files', null, '2'))] as $call) {
			try { $call(); self::fail('Colliding GID accepted'); } catch (\UnexpectedValueException) {}
		}
		self::assertSame($before, $this->rows());
	}

	/** @return void A wrong resource digest cannot turn into an empty or partially trusted restriction. */
	public function testCorruptItemsFailBothReadAndReplacement(): void {
		$this->transaction(fn () => $this->mapper->replace('team', 'files', ['3'], '1'));
		$this->database->dbal->executeStatement('UPDATE ' . GroupResourceScopeMapper::ITEMS_TABLE . ' SET resource_id = ?', ['4']);
		$before = $this->rows();
		foreach ([fn () => $this->mapper->forGroup('team'), fn () => $this->transaction(fn () => $this->mapper->replace('team', 'files', ['5'], '2'))] as $call) {
			try { $call(); self::fail('Corrupt item accepted'); } catch (\UnexpectedValueException) {}
		}
		self::assertSame($before, $this->rows());
	}

	/** @return void Local statements cannot escape transaction ownership, and rolled back rows stay absent. */
	public function testTransactionIsRequiredAndRollbackLeavesNoRestriction(): void {
		try { $this->mapper->replace('team', 'files', [], '1'); self::fail('Write outside transaction'); }
		catch (\LogicException) {}
		try { $this->transaction(function (): void { $this->mapper->replace('team', 'files', [], '1'); throw new \RuntimeException('injected'); }); }
		catch (\RuntimeException) {}
		self::assertSame([], $this->mapper->forGroup('team'));
	}

	/** @return void The upper resource bound is accepted without truncation. */
	public function testTheLimitIsAcceptedAndStoredExactly(): void {
		$items = array_map('strval', range(1, GroupScope::MAX_ITEMS));
		$this->transaction(fn () => $this->mapper->replace('team', 'files', $items, '1'));
		self::assertSame($items, $this->mapper->forModule('team', 'files')->items);
	}
	/** @return void Bounded pages return validated scopes once each, including an explicit empty mode. */
	public function testModePagesPreserveEveryStoredScopeAndIdentity(): void {
		$this->transaction(function (): void {
			$this->mapper->replace('team/a', 'files', ['10'], '1');
			$this->mapper->replace('team/a', 'calendar', [], '1');
			$this->mapper->replace('team/b', 'files', ['20'], '1');
		});
		$first = $this->mapper->modesPage(0, 2);
		$second = $this->mapper->modesPage(2, 2);
		self::assertCount(2, $first);
		self::assertCount(1, $second);
		$identities = [];
		foreach ([...$first, ...$second] as $scope) {
			self::assertInstanceOf(GroupScope::class, $scope);
			$identities[] = $scope->groupId . ':' . $scope->module;
		}
		self::assertCount(3, array_unique($identities));
		self::assertSame([], $this->mapper->modesPage(3, 2));
	}

	/** @return void Pagination cannot hide a corrupt persisted GID/digest association. */
	public function testModePagesRejectStoredIdentityCollisions(): void {
		$this->transaction(fn () => $this->mapper->replace('team', 'files', [], '1'));
		$this->database->dbal->executeStatement('UPDATE mcp_group_scope_modes SET group_id = ?', ['other']);
		$this->expectException(\UnexpectedValueException::class);
		$this->mapper->modesPage(0, 2);
	}

}
