<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Tests\Unit\Tools\Tables\Support\CreateRowsRig;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\DeletionRig;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\ImportRig;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesTestModule;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\FakeTablesWriteApp;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesHandlers;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesScene;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesWriteWiring;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\WriteScene;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Tables\Creation\CreateRowHandler;
use OCA\Mcp\Modules\Tables\Editing\UpdateRowHandler;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\TablesModule;
use OCA\Mcp\Modules\Tables\Writing\CellValueDomain;
use OCA\Mcp\Modules\Tables\Writing\RelationWriteGate;
use OCA\Mcp\Modules\Tables\Writing\RowCurrentState;
use OCA\Mcp\Modules\Tables\Writing\RowWriteColumns;
use OCA\Mcp\Modules\Tables\Writing\RowWriteFlow;
use OCA\Mcp\Modules\Tables\Writing\RowWritePlan;
use OCA\Mcp\Modules\Tables\Writing\RowWritePreflight;
use OCA\Mcp\Modules\Tables\Writing\RowWriter;
use OCA\Mcp\Modules\Tables\Writing\UsergroupWhitelist;
use OCA\Mcp\Modules\Tables\Writing\ViewDefaultsGate;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Effect contract of the Tables module (RE-01): creating a row in a table alice owns, frozen through the endpoint with
 * a fake Tables app whose stored rows and RowService::create() calls are the observable effect.
 */
final class TablesEffectsContractTest extends TestCase {
	private FakeTablesWriteApp $app;
	private EffectsGate $gate;
	/** @var array<string, string> files alice can read */
	private array $files = [];

	/** @return void builds the Tables scene and the endpoint */
	protected function setUp(): void {
		$this->app = WriteScene::app();
		$this->gate = new EffectsGate($this);
		$probe = $this->createStub(CapabilityProbe::class);
		$probe->method('keys')->willReturn(['tables.row_batch_api', 'tables.native_deletion_api', 'tables.native_import_api']);
		$probe->method('supports')->willReturn(true);
		$this->gate->serve(fn (): array => [$this->module()], static fn (): CapabilityRegistry => new CapabilityRegistry([$probe], new NullLogger()));
	}

	/**
	 * The module of one request: the read tools as TablesHandlers wires them, the row writes over the write app with the
	 * plan state under the gate's configuration, every collaborator of the write flow present.
	 *
	 * @return TablesModule the module
	 */
	private function module(): TablesModule {
		$base = TablesHandlers::module($this, TablesScene::app());
		$property = static fn (string $name): object => TablesTestModule::handler($base, $name);
		$flow = $this->flow();
		$rows = new CreateRowsRig($this, $flow, $this->app, new PlanState($this->gate->config()));
		$deletions = new DeletionRig($this, $flow, $this->app, new PlanState($this->gate->config()), EffectsGate::USER);
		$import = new ImportRig($this, $flow, $this->app, new PlanState($this->gate->config()));
		$import->files = $this->files;
		return TablesTestModule::make($property('tables'), $property('views'), $property('columns'), $property('rows'),
			new CreateRowHandler($flow), new UpdateRowHandler($flow), $rows->handler, $rows->preview, $import->handler, $import->preview, ...$deletions->services());
	}

	/**
	 * The row write flow as {@see TablesWriteWiring::flow()} builds it, with alice in the session and the plan state of
	 * the gate.
	 *
	 * @return RowWriteFlow the flow
	 */
	private function flow(): RowWriteFlow {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(EffectsGate::USER);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$guard = new TablesSessionGuard($session);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturnCallback(static fn (string $id): bool => in_array($id, TablesWriteWiring::USERS, true));
		$users->method('get')->willReturnCallback(fn (string $id): ?IUser => in_array($id, TablesWriteWiring::USERS, true) ? $this->createMock(IUser::class) : null);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('groupExists')->willReturnCallback(static fn (string $id): bool => in_array($id, TablesWriteWiring::GROUPS, true));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$preflight = new RowWritePreflight($guard, new RowWriteColumns($this->app), new CellValueDomain(new UsergroupWhitelist($users, $groups, $apps)),
			new RelationWriteGate($this->app), new ViewDefaultsGate($this->app), new RowCurrentState($this->app, $guard));
		return new RowWriteFlow($preflight, new RowWritePlan(new PlanState($this->gate->config()), TablesScene::links($this)),
			new RowWriter($this->app, $guard));
	}

	/** @return void tables_create_row in an owned table: plan, strict confirm, PlanChanged, effect and every refusal */
	public function testCreatingARow(): void {
		$flow = (new CriticalFlow('create-row', 'tables_create_row', 'tables', 'create',
			['table_id' => WriteScene::TABLE, 'cells' => [['column_id' => 11, 'value' => 'Gamma'], ['column_id' => 12, 'value' => 25]]],
			fn (): array => $this->state()))
			// The owner raised the limit of Amount: the value is still valid, but the plan showed the old limit.
			->changing(function (): void {
				$this->app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => 2000]);
			})
			->withoutVisibility('Tables rows live in the Tables database, not in Files: no system tag or excluded folder can hide a table from MCP');
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);
	}

	/** @return void tables_create_rows in an owned table: success, partial, unconfirmed and refused lists */
	public function testCreatingAListOfRows(): void {
		$row = static fn (string $title, int $amount): array => ['cells' => [['column_id' => 11, 'value' => $title], ['column_id' => 12, 'value' => $amount]]];
		$args = ['table_id' => WriteScene::TABLE, 'rows' => [$row('Gamma', 25), $row('Delta', 30)]];
		$this->gate->grant('tables', 'create', true);
		$result = $this->gate->call('tables_create_rows', $args)['body']->result;
		self::assertSame('Table 1', $result->structuredContent->tableName);
		self::assertStringContainsString('Create 2 rows in “Table 1”', $result->content[0]->text);
		$flow = (new CriticalFlow('create-rows', 'tables_create_rows', 'tables', 'create', $args, fn (): array => $this->state()))
			->changing(function (): void {
				$this->app->withRow(WriteScene::TABLE, 9, [11 => 'Added by somebody else']);
			})
			->withoutVisibility('Tables rows live in the Tables database, not in Files: no system tag or excluded folder can hide a table from MCP');
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);

		$list = ['table_id' => WriteScene::TABLE, 'rows' => [$row('One', 1), $row('Two', 2), $row('Three', 3)]];
		foreach (['failAfter' => 'uncertain', 'ok' => 'not_attempted'] as $sink => $group) {
			$plan = $this->gate->call('tables_create_rows', $list);
			$state = $plan['body']->result->structuredContent->plan_state ?? null;
			$this->assertIsString($state, json_encode($plan, JSON_THROW_ON_ERROR));
			$before = $this->state();
			$this->app->afterCreate = function () use ($sink): void {
				$this->app->afterCreate = null;
				$this->app->sink = $sink;
				if ($sink === 'ok') {
					$this->app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => 5000]);
				}
			};
			$answer = $this->gate->call('tables_create_rows', $list + ['confirm' => true, 'plan_state' => $state]);
			$this->app->sink = 'ok';
			$batch = (array)$answer['body']->result->structuredContent->batch;
			$this->assertSame(1, $batch['applied']);
			$this->assertGreaterThan(0, $batch[$group]);
			$this->assertSame($before['creates'] + 1 + $batch['uncertain'], $this->state()['creates'], 'nothing is retried');
		}
	}

	/** @return void tables_delete_row in an owned table: the row and nothing else goes, once, and only as the plan showed it */
	public function testDeletingARow(): void {
		// Once row 5 is gone, the refusal steps ask for row 6.
		$flow = (new CriticalFlow('delete-row', 'tables_delete_row', 'tables', 'delete', fn (): array => ['table_id' => WriteScene::TABLE, 'row_id' => $this->app->rowIds(WriteScene::TABLE)[0]],
			fn (): array => $this->state() + ['deletes' => count($this->app->callsOf('RowService', 'delete'))]))
			->changing(function (): void {
				$this->app->withRow(WriteScene::TABLE, 5, [11 => 'Changed by somebody else', 14 => 'ok'], '2026-10-03 10:00:00');
			})
			->withoutVisibility('Tables rows live in the Tables database, not in Files: no system tag or excluded folder can hide a table from MCP');
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);
	}

	/** @return void tables_delete_view of an owned table: the view goes and its rows stay */
	public function testDeletingAView(): void {
		require_once __DIR__ . '/../../Tools/Tables/Stubs/tables_application.php';
		$this->app->withView(42, WriteScene::TABLE, [11])->sharing('view', WriteScene::VIEW, 'user', 'bob', 'read');
		$flow = (new CriticalFlow('delete-view', 'tables_delete_view', 'tables', 'delete', fn (): array => ['view_id' => $this->app->hasView(WriteScene::VIEW) ? WriteScene::VIEW : 42],
			fn (): array => $this->state() + ['views' => array_values(array_filter([WriteScene::VIEW, 42], $this->app->hasView(...))), 'deletes' => count($this->app->callsOf('ViewService', 'delete'))]))
			->changing(function (): void {
				$this->app->sharing('view', WriteScene::VIEW, 'user', 'frank', 'read');
			})
			->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $body->result->structuredContent->plan_state])
			->withoutVisibility('Tables views live in the Tables database, not in Files: no system tag or excluded folder can hide a view from MCP');
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);
	}

	/** @return void tables_import_file into an owned table: the rows of the file enter once, only from the file the plan showed, and a hidden file is refused */
	public function testImportingAFile(): void {
		$this->files = ['/Clients.csv' => "Title,Amount\nGamma,10\nDelta,20\n"];
		$this->gate->grant('files', 'read', true);
		$flow = (new CriticalFlow('import-file', 'tables_import_file', 'tables', 'import_file', ['table_id' => WriteScene::TABLE, 'path' => '/Clients.csv'],
			fn (): array => $this->state() + ['imports' => count($this->app->callsOf('ImportService', 'importV2'))]))
			->changing(function (): void {
				$this->files['/Clients.csv'] = "Title,Amount\nGamma,10\nEpsilon,30\n";
			})
			->hiding(function (): void {
				$this->files = [];
			}, function (): void {
				$this->files = ['/Clients.csv' => "Title,Amount\nGamma,10\nEpsilon,30\n"];
			});
		(new FlowRunner($this, $this->gate, 'tables'))->run($flow);
	}

	/** @return array{rows: array<int, array<int, mixed>>, creates: int} the stored rows of the table and the RowService creations */
	private function state(): array {
		$rows = [];
		foreach ($this->app->rowIds(WriteScene::TABLE) as $id) {
			$rows[$id] = $this->app->row(WriteScene::TABLE, $id)['data'];
		}
		return ['rows' => $rows, 'creates' => count($this->app->callsOf('RowService', 'create'))];
	}
}
