<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Reading\{ColumnLookup, ScopedColumnLookup};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;

/** Foreign relation columns are omitted, never replaced by a fabricated null. */
final class ScopedColumnLookupTest extends TestCase {
	public function testRelationToExcludedTableIsOmittedWithItsMetadata(): void {
		$inner = $this->createMock(ColumnLookup::class);
		$plain = TableScopeScene::column(['id' => 11, 'tableId' => 1, 'type' => 'text']);
		$relation = TableScopeScene::column(['id' => 12, 'tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 31]]);
		$inner->method('forTable')->with('alice', 1)->willReturn([$plain, $relation]);
		$lookup = new ScopedColumnLookup($inner, TableScopeScene::references(TableScopeScene::scope($this, ['1'])));
		$this->assertSame([$plain], $lookup->forTable('alice', 1));
	}
	public function testViewOfExcludedTableNeverReachesColumnService(): void {
		$inner = $this->createMock(ColumnLookup::class);
		$inner->expects($this->never())->method('forView');
		$lookup = new ScopedColumnLookup($inner, TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:22' => 3]));
		$this->expectException(ToolFailure::class);
		$lookup->forView('alice', 22);
	}
	public function testUnreadableNeverLooksUpAColumn(): void {
		$inner = $this->createMock(ColumnLookup::class);
		$inner->expects($this->never())->method('forTable');
		$lookup = new ScopedColumnLookup($inner, TableScopeScene::references(TableScopeScene::scope($this, new PolicyUnavailable('unreadable'))));
		$this->expectException(PolicyUnavailable::class);
		$lookup->forTable('alice', 1);
	}
	public function testNoRestrictionDelegatesWithoutInspectingMetadata(): void {
		$inner = $this->createMock(ColumnLookup::class);
		$opaque = new \stdClass();
		$inner->method('forView')->with('alice', 21)->willReturn([$opaque]);
		$lookup = new ScopedColumnLookup($inner, TableScopeScene::references(TableScopeScene::scope($this, null)));
		$this->assertSame([$opaque], $lookup->forView('alice', 21));
	}
}
