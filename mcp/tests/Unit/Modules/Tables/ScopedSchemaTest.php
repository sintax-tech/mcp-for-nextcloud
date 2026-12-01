<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Integration\{SchemaAction, SchemaGateway, ScopedSchemaGateway, SchemaTargetReader, ScopedSchemaTargetReader, TableMetadataServices, TableQueryScope};
use PHPUnit\Framework\TestCase;

/** Schema, parent references and sharing use the same selection before preparation and native effects. */
final class ScopedSchemaTest extends TestCase {
	public function testCreateTableIsRefusedWithoutCallingTheNativeAction(): void {
		$scope = TableScopeScene::scope($this, ['1']);
		$refs = TableScopeScene::references($scope);
		$inner = $this->createMock(SchemaGateway::class);
		$inner->expects($this->never())->method('prepare');
		$action = $this->createMock(SchemaAction::class);
		$action->method('name')->willReturn('create_table');
		$this->expectException(TableScopeRefusal::class);
		(new ScopedSchemaGateway($inner, $scope, $refs))->prepare($action, [], 'alice', '2.2');
	}
	public function testAnArgumentParentCannotAdmitAForeignView(): void {
		$scope = TableScopeScene::scope($this, ['1']);
		$refs = TableScopeScene::references($scope, ['view:22' => 3]);
		$inner = $this->createMock(SchemaTargetReader::class);
		$inner->expects($this->never())->method('target');
		$native = $this->createMock(TableMetadataServices::class);
		$this->expectException(TableScopeRefusal::class);
		(new ScopedSchemaTargetReader($inner, $refs, new TableQueryScope($refs, $native)))->target('view', 22, 'alice', 1);
	}
	public function testSharingCannotReadTheRecipientsOfAnExcludedView(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:22' => 3]);
		$inner = $this->createMock(SchemaTargetReader::class);
		$inner->expects($this->never())->method('shares');
		$native = $this->createMock(TableMetadataServices::class);
		$this->expectException(TableScopeRefusal::class);
		(new ScopedSchemaTargetReader($inner, $refs, new TableQueryScope($refs, $native)))->shares('view', 22, 'alice');
	}
}
