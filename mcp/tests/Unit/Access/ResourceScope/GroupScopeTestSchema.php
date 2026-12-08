<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Adds the packaged group schema to a legacy test fixture that now assembles complete policy snapshots. */
final class GroupScopeTestSchema {
	/** Static fixture only. */
	private function __construct() {}

	/**
	 * @param TestCase $test Owning test.
	 * @param SqliteDatabase $database Real fixture connection.
	 * @return void
	 */
	public static function install(TestCase $test, SqliteDatabase $database): void {
		if ($database->dbal->createSchemaManager()->tablesExist(['mcp_group_scope_modes', 'mcp_group_scope_items'])) { return; }
		$mock = static fn (string $class) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$schema = new Schema();
		$wrapper = $mock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
		$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
		(new Version001500Date20261201000000())->changeSchema($mock(IOutput::class), fn () => $wrapper, []);
		foreach ($schema->toSql(new SQLitePlatform()) as $sql) { $database->dbal->executeStatement($sql); }
	}
}
