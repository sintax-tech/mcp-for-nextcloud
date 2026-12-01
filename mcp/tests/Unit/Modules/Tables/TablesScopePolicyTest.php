<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;
use OCA\Mcp\Access\ResourceScope\ScopeActivation;
use OCA\Mcp\Db\IdentityKey;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Modules\Tables\Checking\TableScope;
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use PHPUnit\Framework\TestCase;

/** Real scope storage and the operation resolver, independently of the still-closed shipped barrier. */
final class TablesScopePolicyTest extends TestCase {
	public function testAConfirmationSeesTheNewSelectionInsteadOfThePreviewSelection(): void {
		$fx = new ScopeFixture($this);
		$native = $this->createMock(NativeResourceEnumerator::class);
		$native->method('inaccessible')->with('alice', 'tables', $this->anything())->willReturn([]);
		$writer = $fx->writer(false, $native, new ScopeActivation(['tables' => true]));
		$first = $writer->setResourceScope($fx->revision(), 'root', 'alice', 'tables', ['12']);
		$policy = $fx->policy($writer); $scope = new TableScope($policy);
		$policy->within('alice', function () use ($scope): void {
			$this->assertTrue($scope->allows('alice', 12));
			$this->assertFalse($scope->allows('alice', 13));
		});
		$second = $writer->setResourceScope($first['revision'], 'root', 'alice', 'tables', ['13']);
		$this->assertTrue($second['changed']);
		$policy->within('alice', function () use ($scope): void {
			$this->assertTrue($scope->allows('alice', 13));
			try { $scope->require('alice', 12); $this->fail('Old preview selection reused'); }
			catch (TableScopeRefusal $e) { $this->assertSame(\OCA\Mcp\Modules\Tables\Presentation\TablesMessages::notFound(), $e->getMessage()); }
		});
		$writer->setResourceScope($second['revision'], 'root', 'alice', 'tables', []);
		$policy->within('alice', function () use ($scope): void {
			$this->assertTrue($scope->restricted('alice'));
			$this->assertFalse($scope->allows('alice', 13));
		});
	}
	public function testCorruptScopeStorageIsUnavailableBeforeANativeTableLookup(): void {
		$fx = new ScopeFixture($this);
		$fx->database->dbal->insert(ResourceScopeMapper::MODES_TABLE,
			['user_key' => IdentityKey::user('alice'), 'module' => 'tables', 'user_id' => 'mallory', 'policy_rev' => '1']);
		$writer = $fx->writer(); $policy = $fx->policy($writer); $scope = new TableScope($policy);
		$this->expectException(PolicyUnavailable::class);
		$policy->within('alice', fn () => $scope->require('alice', 12));
	}
}
