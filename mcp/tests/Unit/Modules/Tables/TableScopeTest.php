<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;

/** SC-TB: exact table identity, empty versus absent scope, and failure without widening. */
final class TableScopeTest extends TestCase {
	public function testUnrestrictedKeepsExistingTargetsAndCreation(): void {
		$scope = TableScopeScene::scope($this, null);
		$this->assertFalse($scope->restricted('alice'));
		$this->assertTrue($scope->allows('alice', 12));
		$scope->require('alice', 12);
		$scope->assertMayCreate('alice');
	}
	public function testRestrictedUsesExactPositiveTableId(): void {
		$scope = TableScopeScene::scope($this, ['12', '9223372036854775807']);
		$this->assertTrue($scope->restricted('alice'));
		$this->assertTrue($scope->allows('alice', 12));
		$this->assertTrue($scope->allows('alice', PHP_INT_MAX));
		foreach ([0, -1, 1, 120] as $id) $this->assertFalse($scope->allows('alice', $id));
		$this->assertSame([12], $scope->filter('alice', [1, 12, 120], static fn (int $id): int => $id));
	}
	public function testNothingSelectedRefusesLikeMissingAndCannotCreate(): void {
		foreach ([[], ['13']] as $items) {
			$scope = TableScopeScene::scope($this, $items);
			foreach ([fn () => $scope->require('alice', 12), fn () => $scope->assertMayCreate('alice')] as $call) {
				try { $call(); $this->fail('Excluded target admitted'); }
				catch (ToolFailure $e) { $this->assertSame(TablesMessages::notFound(), $e->getMessage()); }
			}
		}
	}
	public function testUnreadableIsUnavailableEvenForAnEmptyList(): void {
		$scope = TableScopeScene::scope($this, new PolicyUnavailable('Resource scope unavailable'));
		foreach ([fn () => $scope->restricted('alice'), fn () => $scope->allows('alice', 12),
			fn () => $scope->filter('alice', [], static fn (int $id): int => $id), fn () => $scope->assertMayCreate('alice')] as $call) {
			try { $call(); $this->fail('Unreadable scope widened'); }
			catch (PolicyUnavailable $e) { $this->assertSame('Resource scope unavailable', $e->getMessage()); }
		}
	}
}
