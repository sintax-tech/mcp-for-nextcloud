<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\ViewCandidates;
use OCA\Mcp\Modules\Tables\Reading\{ScopedTablesDiscovery, ScopedViewsDiscovery, TablesDiscovery, ViewsDiscovery, TablesPage};
use PHPUnit\Framework\TestCase;

/** Discovery counts/paging see admitted objects only; restricted views use raw candidates before enhancement. */
final class ScopedDiscoveryTest extends TestCase {
	public function testTablesAreFilteredBeforeTotalAndOffset(): void {
		$inner = $this->createMock(TablesDiscovery::class);
		$one = ['table' => TableScopeScene::table(1), 'manages' => true];
		$hidden = ['table' => TableScopeScene::table(3), 'manages' => false];
		$inner->method('tables')->willReturn([$one, $hidden]);
		$found = (new ScopedTablesDiscovery($inner, TableScopeScene::scope($this, ['1'])))->tables('alice');
		$this->assertSame([$one], $found);
		$this->assertSame(TablesPage::of([$one], 1, 1), TablesPage::of($found, 1, 1));
	}
	public function testUnreadableDiscoveryDoesNotReachTheApp(): void {
		$inner = $this->createMock(TablesDiscovery::class);
		$inner->expects($this->never())->method('tables');
		$this->expectException(PolicyUnavailable::class);
		(new ScopedTablesDiscovery($inner, TableScopeScene::scope($this, new PolicyUnavailable('unreadable'))))->tables('alice');
	}
	public function testSharedAndContextViewsAreFilteredByTheirOwnParent(): void {
		$inner = $this->createMock(ViewsDiscovery::class);
		$inner->expects($this->never())->method('views');
		$allowed = new class { public function getTableId(): int { return 1; } };
		$hidden = new class { public function getTableId(): int { return 3; } };
		$raw = $this->createMock(ViewCandidates::class);
		$raw->method('views')->with('alice', [])->willReturn([
			['view' => $hidden, 'via' => ['shared']], ['view' => $allowed, 'via' => ['context']],
		]);
		$views = new ScopedViewsDiscovery($inner, $raw, TableScopeScene::scope($this, ['1']));
		$this->assertSame([['view' => $allowed, 'via' => ['context']]], $views->views('alice', []));
	}
	public function testUnrestrictedViewDiscoveryNeverInvokesTheNewCandidatePath(): void {
		$inner = $this->createMock(ViewsDiscovery::class);
		$inner->method('views')->with('alice', [])->willReturn([]);
		$raw = $this->createMock(ViewCandidates::class);
		$raw->expects($this->never())->method('views');
		$this->assertSame([], (new ScopedViewsDiscovery($inner, $raw, TableScopeScene::scope($this, null)))->views('alice', []));
	}
}
