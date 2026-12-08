<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Integration\{TableMetadataServices, TableQueryScope};
use OCA\Mcp\Modules\Tables\Reading\RowsRequest;
use PHPUnit\Framework\TestCase;

/** Explicit and saved predicates must not become an oracle over an omitted foreign relation. */
final class TableQueryScopeTest extends TestCase {
	public function testExplicitForeignRelationFilterFailsBeforeTheRowReader(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['column:12' => 1]);
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]]);
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->with($this->anything(), 'alice')->willReturnCallback(static fn (string $kind): object => new class($kind === 'table' ? TableScopeScene::table(1) : $column) {
			public function __construct(private object $column) {}
			public function find(int $id): object { return $this->column; }
		});
		$this->expectException(TableScopeRefusal::class);
		(new TableQueryScope($refs, $native))->rows('alice', RowsRequest::of(['table_id' => 1, 'filter' => [[['column_id' => 12, 'operator' => 'is-equal', 'value' => '9']]]]));
	}
	public function testSavedViewRuleOnForeignRelationFailsBeforeQueryOrDefaults(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:21' => 1, 'column:12' => 1]);
		$view = new class {
			public function getFilterArray(): array { return [[['columnId' => 12, 'operator' => 'is-equal', 'value' => '9']]]; }
			public function getSortArray(): array { return []; }
		};
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]]);
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->willReturnCallback(static fn (string $kind): object => new class($kind === 'view' ? $view : $column) {
			public function __construct(private object $value) {}
			public function find(int $id): object { return $this->value; }
		});
		$this->expectException(TableScopeRefusal::class);
		(new TableQueryScope($refs, $native))->view('alice', 21);
	}

	public function testSavedTableSortOnExcludedRelationFailsBeforeTheRowQuery(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['column:12' => 1]);
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]]);
		$native = $this->sortedTable($column);
		$this->expectException(TableScopeRefusal::class);
		(new TableQueryScope($refs, $native))->rows('alice', RowsRequest::of(['table_id' => 1]));
	}
	public function testSavedTableSortOnAdmittedRelationPasses(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1', '3']), ['column:12' => 1, 'column:31' => 3]);
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]]);
		(new TableQueryScope($refs, $this->sortedTable($column)))->rows('alice', RowsRequest::of(['table_id' => 1]));
	}
	public function testSavedTableSortOnPlainColumnPasses(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['column:12' => 1]);
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'text']);
		(new TableQueryScope($refs, $this->sortedTable($column)))->rows('alice', RowsRequest::of(['table_id' => 1]));
	}
	public function testUnrestrictedTableDoesNotReadScopeMetadata(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, null));
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		(new TableQueryScope($refs, $native))->rows('alice', RowsRequest::of(['table_id' => 1]));
	}
	/** @param object $column Metadata returned for column 12. @return TableMetadataServices Saved table sort and its column. */
	private function sortedTable(object $column): TableMetadataServices {
		$table = new class {
			public function getSortArray(): array { return [['columnId' => 12, 'mode' => 'ASC']]; }
		};
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->exactly(2))->method('get')->with($this->anything(), 'alice')
			->willReturnCallback(function (string $kind) use ($table, $column): object {
				$this->assertContains($kind, ['table', 'column']);
				return new class($kind === 'table' ? $table : $column, $kind === 'table' ? 1 : 12) {
					public function __construct(private object $value, private int $expectedId) {}
					public function find(int $id): object {
						\PHPUnit\Framework\Assert::assertSame($this->expectedId, $id);
						return $this->value;
					}
				};
			});
		return $native;
	}
}
