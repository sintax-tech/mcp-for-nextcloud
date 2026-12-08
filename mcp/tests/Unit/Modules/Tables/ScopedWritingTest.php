<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, ScopedRelationWriteGate, RowWriteColumns, ScopedRowWriteColumns, RowWriteRequest, RowWriteTarget};
use OCA\Mcp\Modules\Tables\Integration\{TableMetadataServices, TableQueryScope};
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\Writing\{RowWriteRefusal, RowWritePreflight, CellValueDomain, ViewDefaultsGate, RowCurrentState};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Writes cannot reach a foreign relation parser or weaken native create-only access. */
final class ScopedWritingTest extends TestCase {
	public function testExcludedRelationIsRefusedBeforeNativeParserEvenForNull(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$inner = $this->createMock(RelationWriteGate::class);
		$inner->expects($this->never())->method('check');
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		$gate = new ScopedRelationWriteGate($inner, $refs, new TableQueryScope($refs, $native));
		$this->expectException(TableScopeRefusal::class);
		$gate->check(['id' => 12, 'tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]], 'alice', '2.2.2');
	}
	public function testCreateOnlyTargetUsesExistingNativeWriterAclAndOmitsUnusedRelation(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$inner = $this->createMock(RowWriteColumns::class);
		$request = RowWriteRequest::of(['table_id' => 1, 'cells' => [['column_id' => 11, 'value' => 'hello']]], false);
		$plain = ['id' => 11, 'tableId' => 1, 'type' => 'text'];
		$hidden = ['id' => 12, 'tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]];
		$inner->method('target')->with($request, 'alice')->willReturn(new RowWriteTarget('table', 1, 1, null, [11 => $plain, 12 => $hidden], [], false, '2.2.2'));
		$target = (new ScopedRowWriteColumns($inner, $refs))->target($request, 'alice');
		$this->assertSame([11 => $plain], $target->columns);
		$this->assertFalse($target->ownedByCaller);
	}
	/** @return array<string,array{bool,int}> Creation/update and omitted/unknown column IDs. */
	public static function refusedCells(): array {
		return ['create omitted' => [false, 12], 'create unknown' => [false, 99], 'update omitted' => [true, 12], 'update unknown' => [true, 99]];
	}
	#[DataProvider('refusedCells')]
	public function testOmittedAndUnknownCellsHaveTheSameWriteRefusal(bool $update, int $columnId): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$inner = $this->createMock(RowWriteColumns::class);
		$request = new RowWriteRequest('table', 1, $update ? 7 : null, [$columnId => null], false);
		$hidden = ['id' => 12, 'tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]];
		$inner->method('target')->willReturn(new RowWriteTarget('table', 1, 1, null, [12 => $hidden], [], true, '2.2.2'));
		$domain = $this->createMock(CellValueDomain::class);
		$domain->expects($this->never())->method('cell');
		$relations = $this->createMock(RelationWriteGate::class);
		$relations->expects($this->never())->method('check');
		$defaults = $this->createMock(ViewDefaultsGate::class);
		$defaults->expects($this->never())->method('resolve');
		$current = $this->createMock(RowCurrentState::class);
		$current->expects($this->never())->method('read');
		$preflight = new RowWritePreflight($this->createMock(TablesSessionGuard::class), new ScopedRowWriteColumns($inner, $refs), $domain, $relations, $defaults, $current);
		$this->expectException(RowWriteRefusal::class);
		$this->expectExceptionMessage(RowWriteRefusal::column()->getMessage());
		$preflight->prepare($request, 'alice');
	}
	public function testCreationWithAnUnusedMandatoryHiddenColumnStillRefusesTheTarget(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$inner = $this->createMock(RowWriteColumns::class);
		$request = new RowWriteRequest('table', 1, null, [11 => 'hello'], false);
		$hidden = ['id' => 12, 'tableId' => 1, 'mandatory' => true, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]];
		$inner->method('target')->willReturn(new RowWriteTarget('table', 1, 1, null, [12 => $hidden], [], true, '2.2.2'));
		$this->expectException(TableScopeRefusal::class);
		(new ScopedRowWriteColumns($inner, $refs))->target($request, 'alice');
	}
}
