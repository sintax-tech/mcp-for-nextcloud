<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventRuleActivation, EventRuleConfig, EventRuleTransaction};
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Atomic participation in the existing engine, with no native I/O in the mutex. */
final class EventRuleTransactionTest extends TestCase {
	/** @return void An explicitly closed barrier refuses before native preparation or policy/config effects. */
	public function testClosedBarrierDoesNotEnterTheEngine(): void {
		$engine = $this->createMock(PolicyExecutionContract::class);
		$engine->expects(self::never())->method('runAdmin');
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::never())->method('setValueString');
		self::assertTrue((new EventRuleActivation())->isActive(), 'Event exclusions ship open only in the joint composition.');
		$transaction = new EventRuleTransaction($engine, new EventRuleConfig($config, new \OCA\Mcp\Access\Excluding\Events\EventRuleDocument(\OCA\Mcp\Access\Excluding\Events\EventRuleRegistry::calendar())), new EventRuleActivation(false));
		$this->expectException(ScopeInactive::class);
		$transaction->commit('1', 'alice', static fn () => self::fail('Native admission ran while closed'), static fn () => self::fail('Mutation ran while closed'));
	}

	/** @return void Save, outbox and revision are atomic; duplicate save is a no-op and stale CAS refuses. */
	public function testSaveNoopStaleAndSnapshotUseTheSameEngine(): void {
		$f = new EventRuleFixture($this);
		$revision = $f->policy->revision();
		$prepared = 0;
		$prepare = function () use ($f, &$prepared): void {
			self::assertFalse($f->policy->database->dbal->isTransactionActive());
			$prepared++;
		};
		$identity = EventExclusionIdentity::personal('alice', 'shared-scheduling-uid');
		$result = $f->commands->addPersonal($revision, 'alice', $identity, $prepare);
		self::assertTrue($result['changed']);
		self::assertNotNull($result['receiptId']);
		$snapshot = $f->transaction->snapshot();
		self::assertSame(['revision' => $result['revision'], 'raw' => $f->raw()], $snapshot);
		$rows = $f->policy->eventRows();
		self::assertSame(2, count($rows));
		$noop = $f->commands->addPersonal($result['revision'], 'alice', $identity, $prepare);
		self::assertFalse($noop['changed']);
		self::assertNull($noop['receiptId']);
		self::assertSame($rows, $f->policy->eventRows());
		self::assertSame(2, $prepared);
		$this->expectException(PolicyConflict::class);
		$f->commands->addPersonal($revision, 'alice', EventExclusionIdentity::personal('alice', 'second'), $prepare);
	}

	/** @return void Failure after config persistence rolls back config, receipt, audit and revision together. */
	public function testStorageFailureRollsBackWithoutPrivateExceptionChain(): void {
		$f = new EventRuleFixture($this);
		$revision = $f->policy->revision();
		$f->policy->database->dbal->executeStatement("CREATE TRIGGER reject_event_write AFTER INSERT ON test_event_config BEGIN SELECT RAISE(ABORT, 'private-uid-private-owner'); END");
		try {
			$f->commands->addAdministrative($revision, 'root', EventExclusionIdentity::administrative('scheduled', 'private-uid', null));
			self::fail('Injected failure committed');
		} catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private-uid', $error->getMessage());
		}
		self::assertNull($f->raw());
		self::assertSame($revision, $f->policy->revision());
		self::assertSame([], $f->policy->eventRows());
	}
}
