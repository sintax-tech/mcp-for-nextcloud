<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Migration;

use Doctrine\DBAL\Platforms\{MySQLPlatform, PostgreSQLPlatform, SQLitePlatform};
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Migration\{Version001100Date20261015020000, Version001500Date20261201000000};
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};
use PHPUnit\Framework\TestCase;

/** The group entity adds only its own two empty tables, on fresh installs and upgrades. */
final class GroupScopeSchemaTest extends TestCase {
	/** @return void Existing tables and indexes survive unchanged and re-running the step changes nothing. */
	public function testTheMigrationIsAdditiveIdempotentAndPortable(): void {
		$schema = new Schema();
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
		$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
		$wrapper->method('getTable')->willReturnCallback($schema->getTable(...));
		$closure = fn () => $wrapper;
		$output = $this->createMock(IOutput::class);
		(new Version001100Date20261015020000())->changeSchema($output, $closure, []);
		$before = clone $schema;
		$step = new Version001500Date20261201000000();
		self::assertSame($wrapper, $step->changeSchema($output, $closure, []));
		foreach ($before->getTables() as $table) {
			self::assertEquals($table, $schema->getTable($table->getName()), 'legacy table unchanged');
		}
		foreach ([GroupResourceScopeMapper::MODES_TABLE => ['group_key', 'module'], GroupResourceScopeMapper::ITEMS_TABLE => ['group_key', 'module', 'resource_key']] as $name => $pk) {
			$table = $schema->getTable($name);
			self::assertLessThanOrEqual(24, strlen($name));
			self::assertSame($pk, $table->getPrimaryKey()->getColumns());
			self::assertSame([], $table->getForeignKeys());
			foreach ($table->getColumns() as $column) { self::assertTrue($column->getNotnull()); self::assertNull($column->getDefault()); }
			self::assertSame(64, $table->getColumn('group_key')->getLength());
			self::assertSame(32, $table->getColumn('module')->getLength());
			self::assertFalse($table->hasColumn('user_key'));
			if ($name === GroupResourceScopeMapper::MODES_TABLE) {
				self::assertInstanceOf(\Doctrine\DBAL\Types\TextType::class, $table->getColumn('group_id')->getType());
				self::assertInstanceOf(\Doctrine\DBAL\Types\BigIntType::class, $table->getColumn('policy_rev')->getType());
			} else {
				self::assertSame(64, $table->getColumn('resource_key')->getLength());
				self::assertInstanceOf(\Doctrine\DBAL\Types\TextType::class, $table->getColumn('resource_id')->getType());
			}
		}
		self::assertNull($step->changeSchema($output, $closure, []));
		foreach ([new MySQLPlatform(), new PostgreSQLPlatform(), new SQLitePlatform()] as $platform) {
			$sql = $schema->toSql($platform);
			self::assertCount(4, $sql);
			self::assertStringNotContainsString('FOREIGN KEY', implode('\n', $sql));
		}
		foreach (['preSchemaChange', 'postSchemaChange'] as $method) {
			self::assertSame(SimpleMigrationStep::class, (new \ReflectionMethod($step, $method))->getDeclaringClass()->getName());
		}
	}

	/** @return void Fresh and upgrade schema assembly is identical regardless of which subject store exists first. */
	public function testFreshAndUpgradeProduceTheSameSchema(): void {
		$results = [];
		foreach ([false, true] as $upgrade) {
			$schema = new Schema();
			$wrapper = $this->createMock(ISchemaWrapper::class);
			$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
			$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
			$old = new Version001100Date20261015020000(); $new = new Version001500Date20261201000000();
			foreach ($upgrade ? [$old, $new] : [$new, $old] as $step) {
				$step->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
			}
			$sql = $schema->toSql(new SQLitePlatform()); sort($sql); $results[] = $sql;
		}
		self::assertSame($results[0], $results[1]);
	}
}
