<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Reading\{DiscoveryShapes, ScopedDiscoveryShapes, ColumnLookup};
use PHPUnit\Framework\TestCase;

/** A listed view's columnCount measures the filtered columns, not foreign relation metadata. */
final class ScopedDiscoveryShapesTest extends TestCase {
	public function testViewCountComesFromTheScopedLookup(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('operationUser')->willReturn('alice');
		$policy->method('scopeItems')->with('alice', 'tables')->willReturn(['1']);
		$inner = $this->createMock(DiscoveryShapes::class);
		$view = new class { public function getId(): int { return 21; } public function getTableId(): int { return 1; } };
		$inner->method('view')->with($view, ['shared'])->willReturn(['id' => 21, 'columnCount' => 9]);
		$columns = $this->createMock(ColumnLookup::class);
		$columns->method('forView')->with('alice', 21)->willReturn([new \stdClass()]);
		$shapes = new ScopedDiscoveryShapes($inner, $policy, $columns);
		$this->assertSame(['id' => 21, 'columnCount' => 1], $shapes->view($view, ['shared']));
	}
	public function testNoOperationCannotGuessTheUserOfTheScope(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$inner = $this->createMock(DiscoveryShapes::class);
		$inner->expects($this->never())->method('view');
		$this->expectException(PolicyUnavailable::class);
		(new ScopedDiscoveryShapes($inner, $policy, $this->createMock(ColumnLookup::class)))->view(new \stdClass(), []);
	}
}
