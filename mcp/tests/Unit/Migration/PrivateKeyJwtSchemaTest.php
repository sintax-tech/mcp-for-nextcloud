<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Migration;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Migration\Version000500Date20260930000000;
use OCA\Mcp\Migration\Version001800Date20261219000000;
use OCA\Mcp\OAuth\Storage\AssertionReplay;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** The private_key_jwt step on an installed schema, and the replay table it creates under the production store. */
final class PrivateKeyJwtSchemaTest extends TestCase {
	/** @return void */
	public function testTheStepAddsANullableMethodToGrantsAndTheAssertionTableOnceOnEveryPlatform(): void {
		$schema = new Schema();
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback(fn (string $name): bool => $schema->hasTable($name));
		$wrapper->method('createTable')->willReturnCallback(fn (string $name) => $schema->createTable($name));
		$wrapper->method('getTable')->willReturnCallback(fn (string $name) => $schema->getTable($name));
		$output = $this->createMock(IOutput::class);
		(new Version000500Date20260930000000())->changeSchema($output, fn () => $wrapper, []);
		$step = new Version001800Date20261219000000();
		$this->assertSame($wrapper, $step->changeSchema($output, fn () => $wrapper, []));
		$this->assertNull($step->changeSchema($output, fn () => $wrapper, []), 'a second run changes nothing');
		$method = $schema->getTable('mcp_oauth_tokens')->getColumn('client_auth');
		$this->assertFalse($method->getNotnull());
		$this->assertSame(32, $method->getLength());
		$table = $schema->getTable(AssertionReplay::TABLE);
		$this->assertSame(['jti_hash'], $table->getPrimaryKey()->getColumns());
		$this->assertTrue($table->hasIndex('mcp_oauth_assert_exp'));
		foreach ([new MySQLPlatform(), new PostgreSQLPlatform(), new SQLitePlatform()] as $platform) {
			$this->assertNotEmpty($schema->toSql($platform));
		}
	}

	/** @return void */
	public function testAnIdentifierIsSpentOncePerClientUntilItsAssertionExpires(): void {
		$db = new SqliteDatabase($this, [new Version001800Date20261219000000()]);
		$replay = new AssertionReplay($db->connection());
		$this->assertTrue($replay->spend('https://a.example/c', 'one', 1_000_300, 1_000_000));
		$this->assertFalse($replay->spend('https://a.example/c', 'one', 1_000_300, 1_000_100));
		$this->assertTrue($replay->spend('https://b.example/c', 'one', 1_000_300, 1_000_100), 'identifiers are per client');
		$this->assertTrue($replay->spend('https://a.example/c', 'one', 1_000_900, 1_000_301), 'an expired record is purged');
		$this->assertSame([1_000_900], array_map('intval', $db->dbal->fetchFirstColumn(
			'SELECT expires_at FROM ' . AssertionReplay::TABLE . ' ORDER BY expires_at')), 'both expired records are gone');
	}
}
