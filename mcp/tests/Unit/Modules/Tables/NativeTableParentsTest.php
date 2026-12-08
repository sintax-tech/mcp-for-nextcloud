<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Integration\{NativeTableParents, TableMetadataServices};
use PHPUnit\Framework\TestCase;

/** Identity resolution reads RowSleeve metadata only; failures cannot widen the scope. */
final class NativeTableParentsTest extends TestCase {
	public function testEachNativeChildReaderReturnsItsActualTableWithoutCells(): void {
		foreach (['view', 'column', 'row'] as $kind) {
			$native = $this->createMock(TableMetadataServices::class);
			$native->expects($this->once())->method('get')->with($kind, 'alice')->willReturn(new class {
				public function find(int $id): object {
					if ($id !== 8) throw new \LogicException('Unexpected identity');
					return new class { public function getTableId(): int { return 3; } };
				}
			});
			$this->assertSame(3, (new NativeTableParents($native))->tableOf('alice', $kind, 8));
		}
	}
	public function testTableExistenceReadsOnlyItsIdentity(): void {
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->with('table', 'alice')->willReturn(new class {
			public function find(int $id): object { return new class($id) {
				public function __construct(private int $id) {}
				public function getId(): int { return $this->id; }
			}; }
		});
		$this->assertSame(3, (new NativeTableParents($native))->tableOf('alice', 'table', 3));
	}

	public function testAnOriginReaderFailureIsUnavailableNotAMissingOrUnrestrictedSuccess(): void {
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->willThrowException(new \RuntimeException('private database details'));
		$this->expectException(PolicyUnavailable::class);
		$this->expectExceptionMessage('The Tables resource origin cannot be read.');
		(new NativeTableParents($native))->tableOf('alice', 'row', 8);
	}
	public function testUnknownOrInvalidObjectNeverGetsANativeReader(): void {
		$native = $this->createMock(TableMetadataServices::class);
		$native->expects($this->never())->method('get');
		$parents = new NativeTableParents($native);
		$this->assertNull($parents->tableOf('alice', 'other', 8));
		$this->assertNull($parents->tableOf('alice', 'row', 0));
	}
}
