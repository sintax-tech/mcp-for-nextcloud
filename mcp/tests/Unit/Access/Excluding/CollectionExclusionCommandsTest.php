<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\{CollectionExclusionActivation, CollectionExclusionCommands, CollectionExclusionUndo, CollectionIdentity, CollectionResources};
use OCA\Mcp\Access\Policy\{ScopeInactive, PolicyConflict, PolicyUnavailable, ReceiptNotFound, ReceiptExpired};
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** The administrative writer must remain closed until every content consumer enforces its rules. */
final class CollectionExclusionCommandsTest extends TestCase {
	/** @return void An explicitly closed code barrier refuses before touching config, revision or outbox. */
	public function testExplicitlyClosedBarrierRefusesEveryMutation(): void {
		$execution = $this->createMock(PolicyExecutionContract::class);
		$execution->expects(self::never())->method('runAdmin');
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::never())->method('setValueString');
		$config->expects(self::never())->method('deleteKey');
		self::assertTrue((new CollectionExclusionActivation())->isActive(), 'Collection exclusions ship open only in the joint composition.');
		$commands = new CollectionExclusionCommands($execution, $config, $this->createMock(ITimeFactory::class), new CollectionExclusionActivation(false));
		foreach (['add', 'remove'] as $operation) {
			try {
				$operation === 'add' ? $commands->add('1', 'root', new CollectionIdentity('deck.board', '7'))
					: $commands->remove('1', 'root', 'rule-a');
				self::fail('Incomplete enforcement accepted an administrative rule');
			} catch (ScopeInactive) {
				self::assertTrue(true);
			}
		}
	}
	/** @return void Revision CAS, raw config and receipt/audit share the policy transaction. */
	public function testAtomicSaveNoopStaleAndRollback(): void {
		[$fx, $config, $commands] = $this->fixture();
		$old = $fx->revision();
		$first = $commands->add($old, 'root', new CollectionIdentity('deck.board', '7'));
		self::assertTrue($first['changed']);
		$raw = $config->getValueString('mcp', 'excluded_collections', '', true);
		$document = json_decode($raw, true);
		self::assertSame('deck.board', $document['rules'][0]['kind']);
		self::assertSame('7', $document['rules'][0]['resourceId']);
		self::assertSame($fx->now, $document['rules'][0]['createdAt']);
		$rows = $fx->eventRows();
		$noop = $commands->add($first['revision'], 'root', new CollectionIdentity('deck.board', '7'));
		self::assertFalse($noop['changed']); self::assertNull($noop['receiptId']);
		self::assertSame($rows, $fx->eventRows());
		try { $commands->add($old, 'root', new CollectionIdentity('deck.board', '8')); self::fail('Stale save accepted'); }
		catch (PolicyConflict) {}
		// SQLite trigger fails AFTER the config write; the real policy engine must roll the write back.
		$fx->database->dbal->executeStatement("CREATE TRIGGER reject_collection_write AFTER UPDATE ON test_collection_config BEGIN SELECT RAISE(ABORT, 'test failure'); END");
		try { $commands->add($first['revision'], 'root', new CollectionIdentity('calendar.subscription', '7')); self::fail('Injected write succeeded'); }
		catch (PolicyUnavailable) {}
		self::assertSame($raw, $config->getValueString('mcp', 'excluded_collections', '', true));
		self::assertSame($first['revision'], $fx->revision()); self::assertSame($rows, $fx->eventRows());
	}

	/** @return void Own live receipts undo exact absence; foreign actors, stale revisions and expiry are refused. */
	public function testUndoOwnershipExpiryCasAndMissingConfig(): void {
		[$fx, $config, $commands, $undo] = $this->fixture();
		$first = $commands->add($fx->revision(), 'root', new CollectionIdentity('calendar.collection', '7'));
		self::assertSame([], $undo->users($first['receiptId'], 'root'));
		self::assertNull($undo->users($first['receiptId'], 'bob'));
		try { $undo->restore($first['receiptId'], $first['revision'], 'bob'); self::fail('Foreign undo accepted'); }
		catch (ReceiptNotFound) {}
		$result = $undo->restore($first['receiptId'], $first['revision'], 'root');
		self::assertSame(1, $result['changed']);
		self::assertFalse($config->hasKey('mcp', 'excluded_collections', null));
		try { $undo->restore($first['receiptId'], $result['revision'], 'root'); self::fail('Reused undo accepted'); }
		catch (PolicyConflict) {}
		$second = $commands->add($result['revision'], 'root', new CollectionIdentity('calendar.subscription', '7'));
		$fx->now += 86400;
		try { $undo->restore($second['receiptId'], $second['revision'], 'root'); self::fail('Expired undo accepted'); }
		catch (ReceiptExpired) {}
	}

	/** @return void Removing the last rule preserves an explicit empty document and its undo restores the rule. */
	public function testRemoveAndUndoPreserveExplicitEmptyVersusAbsence(): void {
		[$fx, $config, $commands, $undo] = $this->fixture();
		$first = $commands->add($fx->revision(), 'root', new CollectionIdentity('deck.board', '7'));
		$raw = $config->getValueString('mcp', 'excluded_collections', '', true);
		$id = json_decode($raw, true)['rules'][0]['ruleId'];
		$removed = $commands->remove($first['revision'], 'root', $id);
		self::assertTrue($config->hasKey('mcp', 'excluded_collections', null));
		self::assertSame([], json_decode($config->getValueString('mcp', 'excluded_collections', '', true), true)['rules']);
		$undo->restore($removed['receiptId'], $removed['revision'], 'root');
		self::assertSame($raw, $config->getValueString('mcp', 'excluded_collections', '', true));
	}

	/** @return void Collection undo logs an app-wide null target; user and group log contexts remain byte-identical. */
	public function testAuditLogTargetsDoNotAssumeAUserSubject(): void {
		$fx = new ScopeFixture($this);
		$id = str_repeat('a', 32);
		$raw = '{"v":1,"rules":[]}';
		$payloads = [
			\OCA\Mcp\Access\Excluding\CollectionExclusionReceipt::audit('root', '1', '2', null, $id,
				[['key' => 'excluded_collections', 'before' => $raw, 'after' => null]]),
			\OCA\Mcp\Access\Policy\PolicyEventPayload::audit('root', 'grants.undo', '1', '2', null, $id,
				[['uid' => 'alice', 'key' => 'grant_notes_edit', 'before' => null, 'after' => '1']]),
			\OCA\Mcp\Access\ResourceScope\Groups\GroupScopePayload::audit('root', '1', '2', null, $id,
				[['gid' => 'staff', 'module' => 'files', 'before' => null, 'after' => ['7']]]),
		];
		foreach ($payloads as $index => $payload) {
			$eventId = str_repeat((string)($index + 1), 32);
			$fx->db->beginTransaction();
			$fx->events->append($eventId, \OCA\Mcp\Db\PolicyEventsMapper::KIND_AUDIT, $payload);
			$fx->db->commit();
			$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
			$logger->expects(self::once())->method('info')->with('MCP policy changed', [
				'app' => 'mcp', 'eventId' => $eventId, 'actor' => 'root', 'scope' => $payload['action'],
				'target' => [[null, 'alice', 'staff'][$index]],
				'fromRevision' => '1', 'revision' => '2', 'receiptId' => null, 'undoOf' => $id, 'result' => 'committed',
			]);
			$logger->expects(self::never())->method('warning');
			$time = $this->createMock(ITimeFactory::class); $time->method('getTime')->willReturn($fx->now);
			$processor = new \OCA\Mcp\Access\Policy\PolicyEventProcessor($fx->events, $fx->oauth, $logger, $time);
			self::assertTrue($processor->afterCommit([['id' => $eventId, 'kind' => \OCA\Mcp\Db\PolicyEventsMapper::KIND_AUDIT, 'payload' => $payload]]));
		}
	}

	/** @return array Real policy engine and transactional config double; no native resource or schema is changed. */
	private function fixture(): array {
		$fx = new ScopeFixture($this);
		$db = $fx->database->dbal;
		$db->executeStatement('CREATE TABLE test_collection_config (app TEXT, name TEXT, value TEXT, PRIMARY KEY(app,name))');
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturnCallback(fn ($app, $key) => $db->fetchOne('SELECT value FROM test_collection_config WHERE app=? AND name=?', [$app, $key]) !== false);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $db->fetchOne('SELECT value FROM test_collection_config WHERE app=? AND name=?', [$app, $key]) ?: $default);
		$config->method('setValueString')->willReturnCallback(function ($app, $key, $raw) use ($db): bool {
			self::assertTrue($db->isTransactionActive());
			$db->executeStatement('INSERT INTO test_collection_config VALUES (?,?,?) ON CONFLICT(app,name) DO UPDATE SET value=excluded.value', [$app, $key, $raw]); return true;
		});
		$config->method('deleteKey')->willReturnCallback(function ($app, $key) use ($db): void {
			self::assertTrue($db->isTransactionActive()); $db->executeStatement('DELETE FROM test_collection_config WHERE app=? AND name=?', [$app, $key]);
		});
		$time = $this->createMock(ITimeFactory::class); $time->method('getTime')->willReturnCallback(fn () => $fx->now);
		$resources = $this->createMock(CollectionResources::class);
		$resources->method('assertSelectable')->willReturnCallback(function () use ($db): void { self::assertFalse($db->isTransactionActive()); });
		$commands = new CollectionExclusionCommands($fx->writer(), $config, $time, new CollectionExclusionActivation(true), $resources);
		return [$fx, $config, $commands, new CollectionExclusionUndo($fx->events, $time, $commands)];
	}

}
