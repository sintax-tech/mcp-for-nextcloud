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
		$native->method('get')->with('column', 'alice')->willReturn(new class($column) {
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
}
