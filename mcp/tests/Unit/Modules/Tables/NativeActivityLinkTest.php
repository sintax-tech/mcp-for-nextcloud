<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Checking\{TableReferences, TableScopeRefusal};
use OCA\Mcp\Modules\Tables\Integration\{NativeActivityLink, TableMetadataServices, TableQueryScope, TablesServices};
use OCA\Mcp\Modules\Tables\{TablesLinks, TablesSessionGuard};
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Item links in Activity obey the same restrictions as opening a native table or view. */
final class NativeActivityLinkTest extends TestCase {
	public function testSelectedTablesExcludeAnUnselectedTableAndAllApplications(): void {
		$native = $this->createMock(TablesServices::class);
		$native->expects($this->never())->method('version');
		$native->expects($this->never())->method('tableService');
		$scope = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		$link = $this->link($native, $scope, $this->createStub(TableMetadataServices::class));
		self::assertNull($link->url('alice', 'application', 1));
		$this->expectException(TableScopeRefusal::class);
		$link->url('alice', 'table', 2);
	}

	#[DataProvider('viewRelations')]
	public function testAViewWithAnExcludedRelationHasNoRoute(array $sort, array $columns): void {
		$scope = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:21' => 1, 'column:12' => 1]);
		$view = new class($sort, $columns) {
			public function __construct(private array $sort, private array $columns) {}
			public function getId(): int { return 21; }
			public function getFilterArray(): array { return []; }
			public function getSortArray(): array { return $this->sort; }
			public function getColumnIds(): array { return $this->columns; }
		};
		$service = new class($view) {
			public function __construct(private object $view) {}
			public function find(int $id, bool $check = true, string $uid = 'alice'): object {
				TestCase::assertSame([21, true, 'alice'], [$id, $check, $uid]);
				return $this->view;
			}
		};
		$column = TableScopeScene::column(['tableId' => 1, 'type' => 'relation',
			'customSettings' => ['relationType' => 'table', 'targetId' => 2, 'labelColumn' => 31]]);
		$native = $this->createMock(TablesServices::class);
		$native->expects($this->once())->method('viewService')->with('alice')->willReturn($service);
		$metadata = $this->createStub(TableMetadataServices::class);
		$metadata->method('get')->willReturnMap([
			['view', 'alice', $service],
			['column', 'alice', new class($column) {
				public function __construct(private object $column) {}
				public function find(int $id): object { return $this->column; }
			}],
		]);
		$this->expectException(TableScopeRefusal::class);
		$this->link($native, $scope, $metadata)->url('alice', 'view', 21);
	}

	public static function viewRelations(): iterable {
		yield 'stored order' => [[['columnId' => 12, 'mode' => 'ASC']], []];
		yield 'displayed relation' => [[], [12]];
	}

	/** @param TablesServices $native Actor-aware reads. @param TableReferences $scope Selected tables.
	 * @param TableMetadataServices $metadata View and relation metadata. @return NativeActivityLink Production adapter. */
	private function link(TablesServices $native, TableReferences $scope, TableMetadataServices $metadata): NativeActivityLink {
		$session = $this->createStub(TablesSessionGuard::class);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->expects($this->never())->method('linkToRouteAbsolute');
		return new NativeActivityLink($native, $scope, new TableQueryScope($scope, $metadata), $session, new TablesLinks($urls));
	}
}
