<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventReferenceCommands, EventRuleActivation, EventRuleCommands, EventRuleConfig, EventRuleDocument, EventRuleRegistry, EventRuleTransaction, EventRuleUndo};
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Real existing policy engine and a config double on that engine's SQLite connection. */
final class EventRuleFixture {
	public ScopeFixture $policy;
	public IAppConfig $config;
	public EventRuleDocument $document;
	public EventRuleTransaction $transaction;
	public EventRuleCommands $commands;
	public EventReferenceCommands $references;
	public EventRuleUndo $undo;
	/** Reads of the shared Calendar mutation clock, independent of the engine fixture clock. */
	public int $clockReads = 0;

	/** @param TestCase $test Owning test. @param bool $active Test-only enforcement proof flag. */
	public function __construct(TestCase $test, bool $active = true) {
		$this->policy = new ScopeFixture($test);
		$db = $this->policy->database->dbal;
		$db->executeStatement('CREATE TABLE test_event_config (app TEXT, name TEXT, value TEXT, PRIMARY KEY(app,name))');
		$mock = static fn (string $type) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $type);
		$this->config = $mock(IAppConfig::class);
		$this->config->method('hasKey')->willReturnCallback(fn ($app, $key) => $db->fetchOne('SELECT value FROM test_event_config WHERE app=? AND name=?', [$app, $key]) !== false);
		$this->config->method('getValueString')->willReturnCallback(function ($app, $key, $default = '') use ($db): string {
			$value = $db->fetchOne('SELECT value FROM test_event_config WHERE app=? AND name=?', [$app, $key]);
			return $value === false ? $default : $value;
		});
		$this->config->method('setValueString')->willReturnCallback(function ($app, $key, $raw) use ($db): bool {
			TestCase::assertTrue($db->isTransactionActive());
			$db->executeStatement('INSERT INTO test_event_config VALUES (?,?,?) ON CONFLICT(app,name) DO UPDATE SET value=excluded.value', [$app, $key, $raw]);
			return true;
		});
		$this->config->method('deleteKey')->willReturnCallback(function ($app, $key) use ($db): void {
			TestCase::assertTrue($db->isTransactionActive());
			$db->executeStatement('DELETE FROM test_event_config WHERE app=? AND name=?', [$app, $key]);
		});
		$time = $mock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(function (): int { ++$this->clockReads; return $this->policy->now; });
		$this->document = new EventRuleDocument(EventRuleRegistry::calendar());
		$this->transaction = new EventRuleTransaction($this->policy->writer(), new EventRuleConfig($this->config, $this->document), new EventRuleActivation($active), $time);
		$this->commands = new EventRuleCommands($this->transaction, $this->document, $time);
		$this->references = new EventReferenceCommands($this->transaction, $this->document, $time);
		$this->undo = new EventRuleUndo($this->policy->events, $time, $this->commands);
	}

	/** @return string|null Exact persisted presence/value, without a transactional write. */
	public function raw(): ?string {
		$value = $this->policy->database->dbal->fetchOne('SELECT value FROM test_event_config WHERE app=? AND name=?', ['mcp', EventRuleConfig::KEY]);
		return $value === false ? null : $value;
	}

	/** @param string $raw Strict test seed, before a command. @return void */
	public function seed(string $raw): void {
		$this->policy->database->dbal->executeStatement('INSERT INTO test_event_config VALUES (?,?,?)', ['mcp', EventRuleConfig::KEY, $raw]);
	}
}
