<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Integration\{TableMetadataServices, TableQueryScope};
use OCA\Mcp\Modules\Tables\Reading\{RowReader, RowsRequest, ScopedRowReader};
use PHPUnit\Framework\TestCase;

/** Row target admission precedes native row queries, including a view whose actual parent is excluded. */
final class ScopedRowReaderTest extends TestCase {
	public function testExcludedTableDoesNotReachAnyNativeQueryOrRowReader(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$inner = $this->createMock(RowReader::class);
		$inner->expects($this->never())->method('page');
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		$this->expectException(TableScopeRefusal::class);
		(new ScopedRowReader($inner, new TableQueryScope($refs, $native)))->page(RowsRequest::of(['table_id' => 3]), 'alice');
	}
	public function testExcludedViewParentDoesNotReachAnyNativeRowQuery(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:22' => 3]);
		$inner = $this->createMock(RowReader::class);
		$inner->expects($this->never())->method('page');
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		$this->expectException(TableScopeRefusal::class);
		(new ScopedRowReader($inner, new TableQueryScope($refs, $native)))->page(RowsRequest::of(['view_id' => 22]), 'alice');
	}
	public function testUnreadablePolicyNeverBecomesAnEmptySuccessfulRowPage(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, new PolicyUnavailable('scope unavailable')));
		$inner = $this->createMock(RowReader::class);
		$inner->expects($this->never())->method('page');
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		$this->expectException(PolicyUnavailable::class);
		(new ScopedRowReader($inner, new TableQueryScope($refs, $native)))->page(RowsRequest::of(['table_id' => 1]), 'alice');
	}
}
