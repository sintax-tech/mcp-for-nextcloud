<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Cards\{CardRuleActivation, CardRuleCodec, CardRuleCommands, CardRuleConfig, CardRuleTransaction, CardRuleUndo};
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Real policy CAS/transaction/outbox exercise both independent card layers and opaque receipt undo. */
final class CardRuleCommandsTest extends TestCase {
	/** @return void An explicitly closed barrier refuses before opening the shared execution engine. */
	public function testExplicitlyClosedBarrierRefusesBeforeAnyStorage(): void {
		$execution = $this->createMock(PolicyExecutionContract::class);
		$execution->expects(self::never())->method('runAdmin');
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::never())->method('clearCache');
		self::assertTrue((new CardRuleActivation())->isActive(), 'Card exclusions ship open only in the joint composition.');
		$transaction = new CardRuleTransaction($execution, new CardRuleConfig($config), new CardRuleActivation(false));
		$this->expectException(ScopeInactive::class);
		$transaction->commit('0', 'alice', static fn () => null, static fn () => null);
	}

	/** @return void A duplicate still checks READ outside the mutex, creates no event and cannot advance a stale revision. */
	public function testAdmissionNoopCasAndRollbackAreAtomic(): void {
		[$fx, $config, $commands] = $this->fixture();
		$admissions = 0;
		$admit = function () use ($fx, &$admissions): void { self::assertFalse($fx->database->dbal->isTransactionActive()); $admissions++; };
		$original = $fx->revision();
		$first = $commands->markPersonal($original, 'alice', '7', $admit);
		$raw = $config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true);
		$events = $fx->eventRows();
		$noop = $commands->markPersonal($first['revision'], 'alice', '7', $admit);
		self::assertSame(['revision' => $first['revision'], 'changed' => false, 'receiptId' => null], $noop);
		self::assertSame(2, $admissions); self::assertSame($events, $fx->eventRows());
		try { $commands->addAdministrative($original, 'admin', '8'); self::fail('Stale revision accepted'); } catch (PolicyConflict) {}
		$fx->database->dbal->executeStatement("CREATE TRIGGER reject_card_write AFTER UPDATE ON test_card_config BEGIN SELECT RAISE(ABORT, 'test failure'); END");
		try { $commands->addAdministrative($first['revision'], 'admin', '8'); self::fail('Partial transaction accepted'); } catch (PolicyUnavailable) {}
		self::assertSame($raw, $config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true));
		self::assertSame($events, $fx->eventRows()); self::assertSame($first['revision'], $fx->revision());
	}

	/** @return void Administrative removal can remove a private mark, but personal removal cannot touch another layer or actor. */
	public function testLayerOwnershipAndAdministrativeRemoval(): void {
		[$fx, $config, $commands, $undo] = $this->fixture();
		$first = $commands->markPersonal($fx->revision(), 'alice', '7', static fn () => null);
		$document = (new CardRuleCodec())->decode($config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true));
		$id = $document->personal[0]->ruleId;
		try { $commands->unmarkPersonal($first['revision'], 'bob', $id); self::fail('Foreign removal accepted'); } catch (InvalidArgumentException) {}
		$removed = $commands->removeAdministrative($first['revision'], 'admin', $id);
		self::assertSame([], (new CardRuleCodec())->decode($config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true))->personal);
		$undo->administrative('admin', $removed['receiptId']);
		self::assertEquals($document, (new CardRuleCodec())->decode($config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true)));
	}

	/** @return void Personal and administrative layers coexist, and removing a personal mark cannot reopen admin protection. */
	public function testRemovingPersonalMarkPreservesAdministrativeProtection(): void {
		[$fx, $config, $commands] = $this->fixture();
		$first = $commands->markPersonal($fx->revision(), 'alice', '7', static fn () => null);
		$personal = (new CardRuleCodec())->decode($config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true))->personal[0];
		$admin = $commands->addAdministrative($first['revision'], 'admin', '7');
		$noop = $commands->addAdministrative($admin['revision'], 'admin', '7');
		self::assertFalse($noop['changed']); self::assertNull($noop['receiptId']);
		$commands->unmarkPersonal($admin['revision'], 'alice', $personal->ruleId);
		$document = (new CardRuleCodec())->decode($config->getValueString('mcp', CardRuleConfig::CONFIG_KEY, '', true));
		self::assertSame([], $document->personal); self::assertCount(1, $document->administrative);
		self::assertTrue($document->excludes('alice', '7')); self::assertTrue($document->excludes('bob', '7'));
	}

	/** @return void A native denial before the mutex leaves revision, document presence and outbox untouched. */
	public function testNativeDenialCannotCreateAPolicyReceipt(): void {
		[$fx, $config, $commands] = $this->fixture();
		$revision = $fx->revision(); $events = $fx->eventRows();
		try { $commands->markPersonal($revision, 'alice', '7', static function (): void { throw new InvalidArgumentException('private account'); }); self::fail('Native denial accepted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Card rule unavailable', $error->getMessage()); self::assertNull($error->getPrevious()); }
		self::assertSame($revision, $fx->revision()); self::assertSame($events, $fx->eventRows());
		self::assertFalse($config->hasKey('mcp', CardRuleConfig::CONFIG_KEY, null));
	}

	/** @return void Missing, foreign, wrong-layer, moved-revision, expired and reused receipts expose one identical refusal. */
	public function testUndoIsGenericAndRestoresExactAbsence(): void {
		[$fx, $config, $commands, $undo] = $this->fixture();
		$first = $commands->markPersonal($fx->revision(), 'alice', '7', static fn () => null);
		foreach ([fn () => $undo->personal('bob', $first['receiptId']), fn () => $undo->administrative('alice', $first['receiptId']),
			fn () => $undo->personal('alice', str_repeat('f', 32))] as $operation) { $this->assertUnavailableReceipt($operation); }
		$restored = $undo->personal('alice', $first['receiptId']);
		self::assertNull($restored['receiptId']); self::assertFalse($config->hasKey('mcp', CardRuleConfig::CONFIG_KEY, null));
		$this->assertUnavailableReceipt(fn () => $undo->personal('alice', $first['receiptId']));
		$second = $commands->markPersonal($restored['revision'], 'alice', '8', static fn () => null);
		$commands->addAdministrative($second['revision'], 'admin', '9');
		$this->assertUnavailableReceipt(fn () => $undo->personal('alice', $second['receiptId']));
		$third = $commands->markPersonal($fx->revision(), 'alice', '10', static fn () => null);
		$fx->now += 86400;
		$this->assertUnavailableReceipt(fn () => $undo->personal('alice', $third['receiptId']));
	}

	/** @param callable $operation Unusable receipt attempt. @return void No receipt identity/ownership oracle. */
	private function assertUnavailableReceipt(callable $operation): void {
		try { $operation(); self::fail('Unusable receipt accepted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Protection receipt unavailable', $error->getMessage()); self::assertNull($error->getPrevious()); }
	}

	/** @return array Real shared engine plus transactional official-config double; no production schema. */
	private function fixture(): array {
		$fx = new ScopeFixture($this);
		$db = $fx->database->dbal;
		$db->executeStatement('CREATE TABLE test_card_config (app TEXT, name TEXT, value TEXT, PRIMARY KEY(app,name))');
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturnCallback(fn ($app, $key) => $db->fetchOne('SELECT value FROM test_card_config WHERE app=? AND name=?', [$app, $key]) !== false);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $db->fetchOne('SELECT value FROM test_card_config WHERE app=? AND name=?', [$app, $key]) ?: $default);
		$config->method('setValueString')->willReturnCallback(function ($app, $key, $raw) use ($db): bool {
			self::assertTrue($db->isTransactionActive());
			$db->executeStatement('INSERT INTO test_card_config VALUES (?,?,?) ON CONFLICT(app,name) DO UPDATE SET value=excluded.value', [$app, $key, $raw]); return true;
		});
		$config->method('deleteKey')->willReturnCallback(function ($app, $key) use ($db): void {
			self::assertTrue($db->isTransactionActive()); $db->executeStatement('DELETE FROM test_card_config WHERE app=? AND name=?', [$app, $key]);
		});
		$time = $this->createMock(ITimeFactory::class); $time->method('getTime')->willReturnCallback(fn () => $fx->now);
		$commands = new CardRuleCommands(new CardRuleTransaction($fx->writer(), new CardRuleConfig($config), new CardRuleActivation(true)), new CardRuleCodec(), $time);
		return [$fx, $config, $commands, new CardRuleUndo($fx->events, $time, $commands)];
	}
}
