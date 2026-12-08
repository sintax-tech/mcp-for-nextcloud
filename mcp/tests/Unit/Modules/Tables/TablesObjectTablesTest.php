<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Checking\TableParents;
use OCA\Mcp\Modules\Tables\Integration\TablesObjectTables;
use PHPUnit\Framework\TestCase;

/** Native notification object IDs inherit an existing current table, including row metadata without cells. */
final class TablesObjectTablesTest extends TestCase {
	public function testAllNativeTypesAndUnknownObjectsUseTheCurrentExistingParent(): void {
		$scope = TableScopeScene::scope($this, ['1', '7']);
		$parents = $this->createMock(TableParents::class);
		$parents->method('tableOf')->willReturnCallback(static fn (string $uid, string $kind, int $id): ?int => [
			'table:1' => 1, 'view:21' => 1, 'column:12' => 3, 'row:8' => 1,
		][$kind . ':' . $id] ?? null);
		$port = new TablesObjectTables($scope, $parents);
		$this->assertTrue($port->allows('alice', 'tables_table', '1'));
		$this->assertTrue($port->allows('alice', 'tables_view', '21'));
		$this->assertTrue($port->allows('alice', 'tables_row', '8'));
		$this->assertFalse($port->allows('alice', 'tables_column', '12'));
		$this->assertFalse($port->allows('alice', 'tables_table', '7'), 'A saved ID is not proof that its deleted table exists');
		foreach ([['tables_view', '999'], ['tables_view', '021'], ['tables_table', '1e0'], ['unknown', '1']] as [$kind, $id]) $this->assertFalse($port->allows('alice', $kind, $id));
	}
	public function testUnrestrictedKeepsTheLegacyOpaqueNotificationWithoutNativeLookups(): void {
		$parents = $this->createMock(TableParents::class);
		$parents->expects($this->never())->method('tableOf');
		$port = new TablesObjectTables(TableScopeScene::scope($this, null), $parents);
		$this->assertTrue($port->allows('alice', 'unknown', 'not-an-id'));
	}
}
