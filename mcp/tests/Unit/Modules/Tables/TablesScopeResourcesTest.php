<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Checking\ViewCandidates;
use OCA\Mcp\Modules\Tables\Integration\{TablesScopeResources, TablesServices};
use OCA\Mcp\Modules\Tables\Reading\TablesDiscovery;
use PHPUnit\Framework\TestCase;

/** Management sees native resources independently of MCP grants, including a parent reachable only through a view. */
final class TablesScopeResourcesTest extends TestCase {
	public function testViewOnlyShareOffersTheParentWithNoForbiddenTitleLookup(): void {
		$tables = $this->createMock(TablesDiscovery::class);
		$tables->method('tables')->with('bob')->willReturn([]);
		$views = $this->createMock(ViewCandidates::class);
		$views->method('views')->with('bob', [])->willReturn([['view' => new class {
			public function getTableId(): int { return 1; }
		}, 'via' => ['shared']]]);
		$source = new TablesScopeResources($tables, $views);
		$items = $source->candidates('bob', 'tables', null)['items'];
		$this->assertSame(['1'], array_column($items, 'id'));
		$this->assertStringContainsString('1', $items[0]['name']);
		$this->assertNull($items[0]['path']);
		$this->assertFalse($items[0]['excluded']);
		$this->assertSame([], $source->inaccessible('bob', 'tables', ['1']));
		$this->assertSame(['3'], $source->inaccessible('bob', 'tables', ['1', '3']));
	}
	public function testFlatFamilyRejectsAParentBeforeAnyNativeRead(): void {
		$tables = $this->createMock(TablesDiscovery::class);
		$tables->expects($this->never())->method('tables');
		$views = $this->createMock(ViewCandidates::class);
		$this->expectException(\InvalidArgumentException::class);
		(new TablesScopeResources($tables, $views))->candidates('alice', 'tables', '1');
	}
}
