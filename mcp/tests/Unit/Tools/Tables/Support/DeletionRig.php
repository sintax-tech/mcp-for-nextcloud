<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Deletion\{DeleteRowHandler, DeleteRowPreview, DeleteViewHandler, DeleteViewPreview, RowDeletionPlan, ViewDeletionPlan};
use OCA\Mcp\Modules\Tables\Integration\{NativeTableParents, NativeViewCandidates, NodeAudience, RowBatchReader, RowCounter, RowFingerprint, RowRemover, SavedViewFilter, SchemaServices, SchemaTargetReader, ScopedSchemaTargetReader, TableMetadataServices, TableQueryScope, ViewDefinition, ViewDependents, ViewRemover};
use OCA\Mcp\Modules\Tables\Reading\{ColumnLookup, RelationUses, RowReader, RowTotal, TablesDiscovery};
use OCA\Mcp\Modules\Tables\Writing\RowWriteFlow;
use OCA\Mcp\Tests\Unit\Modules\Tables\TableScopeScene;
use PHPUnit\Framework\TestCase;

/** The two deletions and the total over {@see FakeTablesWriteApp}, with their real collaborators. */
final class DeletionRig {
	public readonly DeleteRowHandler $row;
	public readonly DeleteRowPreview $rowPreview;
	public readonly DeleteViewHandler $view;
	public readonly DeleteViewPreview $viewPreview;
	public readonly RowTotal $total;

	/**
	 * @param TestCase $test the running test
	 * @param RowWriteFlow $flow the row writes, whose preflight and plan the deletion shares
	 * @param FakeTablesWriteApp $app the app
	 * @param PlanState $states plan states
	 * @param string $user session user
	 * @param list<string>|null $scope tables the account is limited to, null for all
	 */
	public function __construct(TestCase $test, RowWriteFlow $flow, FakeTablesWriteApp $app, PlanState $states, string $user = 'alice', ?array $scope = null) {
		$part = static fn (object $owner, string $name): object => (fn () => $this->$name)->call($owner);
		$session = $part($part($flow, 'writer'), 'session');
		$metadata = new class($app) implements TableMetadataServices {
			/** @param FakeTablesWriteApp $app the app */
			public function __construct(private FakeTablesWriteApp $app) {
			}

			/** {@inheritDoc} */
			public function get(string $kind, string $uid): object {
				return $this->app->metadata($kind);
			}
		};
		$schema = \Closure::bind(static fn (): object => TestCase::createStub(SchemaServices::class), null, TestCase::class)();
		$schema->method('version')->willReturnCallback(static fn (): string => $app->version());
		$schema->method('get')->willReturnCallback(static function (string $name, string $uid) use ($app, $session): object {
			$session->assertCaller($uid);
			return $app->native('OCA\\Tables\\' . match ($name) {
				'views' => 'Service\\ViewService',
				'shares' => 'Service\\ShareService',
				'permissions' => 'Service\\PermissionsService',
				'tableMapper' => 'Db\\TableMapper',
				'viewMapper' => 'Db\\ViewMapper',
				'contextNodeMapper' => 'Db\\ContextNodeRelationMapper',
			}, $uid);
		});
		$schema->method('nodeType')->willReturnCallback(static fn (string $type): int => $type === 'view' ? 1 : 0);
		$parents = new NativeTableParents($metadata);
		$references = new TableReferences(TableScopeScene::scope($test, $scope, $user), $parents);
		$columns = new ColumnLookup($app);
		$reader = new RowReader($app, $columns, $session, $states);
		$uses = new RelationUses(new TablesDiscovery($app), new NativeViewCandidates($app, $metadata), $columns, $reader, $references, $parents);
		$targets = new ScopedSchemaTargetReader(new SchemaTargetReader($schema), $references, new TableQueryScope($references, $metadata));
		$audience = new NodeAudience($schema);
		$rows = new RowDeletionPlan($part($flow, 'preflight'), $part($flow, 'plans'), new RowBatchReader($app), $uses, $audience, new RowFingerprint($app, $session), $states);
		$views = new ViewDeletionPlan(new ViewDefinition($targets, new SavedViewFilter($columns)), $schema, $audience, new ViewDependents($targets, $app), $uses, TablesScene::links($test), $states);
		$this->row = new DeleteRowHandler($rows, new RowRemover($app, $session, $references, $parents));
		$this->rowPreview = new DeleteRowPreview($rows);
		$this->view = new DeleteViewHandler($views, new ViewRemover($schema, $references, $parents));
		$this->viewPreview = new DeleteViewPreview($views);
		$this->total = new RowTotal(new RowCounter($app, $session, TablesRowsWiring::capabilities($app->version())), $columns, $reader);
	}

	/** @return list<object> the handlers and previews, for the container of a module */
	public function services(): array {
		return [$this->row, $this->rowPreview, $this->view, $this->viewPreview];
	}

	/**
	 * @param TestCase $test the running test
	 * @param FakeTablesWriteApp $app the app
	 * @param string $user session user
	 * @param list<string>|null $scope tables the account is limited to, null for all
	 * @return self the tools for that user
	 */
	public static function of(TestCase $test, FakeTablesWriteApp $app, string $user = 'alice', ?array $scope = null): self {
		$flow = TablesWriteWiring::flow($test, $app, $user);
		$plans = (fn () => $this->plans)->call($flow);
		return new self($test, $flow, $app, (fn () => $this->states)->call($plans), $user, $scope);
	}
}
