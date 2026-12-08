<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables;

use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient, ServiceSwitchFixture};
use OCA\Mcp\Tests\Integration\Tables\Write\WriteCellScene;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** SC-TB through actual Basic/Bearer requests, with native-API fixtures and independent database effect snapshots. */
#[Group('tables')]
final class ScopedTablesHttpTest extends IntegrationTestCase {
	private ?ServiceSwitchFixture $switch = null;
	private ?TablesScopeActors $actors = null;
	private ?TablesScopeScene $scene = null;

	/** @return void Each real Tables cell gets disposable native resources; no additional harness app or workflow. */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_TABLES') !== '1') self::markTestSkipped('Tables cell only');
		$this->switch = ServiceSwitchFixture::open();
		$this->actors = new TablesScopeActors();
		try {
			$this->actors->enable();
			$this->scene = new TablesScopeScene();
			$this->scene->seed();
		} catch (\Throwable $e) { $this->close(); throw $e; }
	}
	/** @return void Restore selections before deleting their native resources, even after a failed assertion. */
	protected function tearDown(): void { try { $this->close(); } finally { parent::tearDown(); } }
	/** @return void Cleanup only the actors/resources owned by this fixture. */
	private function close(): void {
		try { $this->actors?->restore(); }
		finally {
			try { $this->scene?->close(); }
			finally { $this->switch?->restore(); }
		}
		$this->actors = null; $this->scene = null; $this->switch = null;
	}

	public function testBothLoginsFilterBeforeCountsAndOmitForeignRelationMetadataAndCells(): void {
		$s = $this->scene;
		$this->actors->scope(WriteCellScene::OWNER, [$s->source]);
		foreach (['basic', 'bearer'] as $kind) {
			$client = $this->client(WriteCellScene::OWNER, $kind);
			$tables = $client->tool('tables_list_tables');
			self::assertTrue($tables->ok(), $tables->describe());
			self::assertSame([$s->source], array_column($tables->json()['tables'], 'id'));
			self::assertSame(1, $tables->json()['total']);
			$columns = $client->tool('tables_list_columns', ['table_id' => $s->source]);
			self::assertTrue($columns->ok(), $columns->describe());
			self::assertSame([$s->plain], array_column($columns->json()['columns'], 'id'));
			self::assertStringNotContainsString('targetId', $columns->text());
			self::assertStringNotContainsString('labelColumn', $columns->text());
			$rows = $client->tool('tables_list_rows', ['table_id' => $s->source]);
			self::assertTrue($rows->ok(), $rows->describe());
			self::assertSame([$s->plain], array_column($rows->json()['rows'][0]['cells'], 'columnId'));
			$views = $client->tool('tables_list_views');
			self::assertTrue($views->ok(), $views->describe());
			$view = array_values(array_filter($views->json()['views'], static fn (array $view): bool => $view['id'] === $s->view));
			self::assertCount(1, $view);
			self::assertSame(1, $view[0]['columnCount']);
			$excluded = $client->tool('tables_list_rows', ['table_id' => $s->destination]);
			$missing = $client->tool('tables_list_rows', ['table_id' => TablesCellScene::MISSING]);
			self::assertTrue($excluded->isError(), $excluded->describe());
			self::assertSame($missing->fingerprint(), $excluded->fingerprint());
		}
		$this->actors->scope(WriteCellScene::OWNER, [$s->source, $s->destination]);
		$columns = $this->client(WriteCellScene::OWNER)->tool('tables_list_columns', ['table_id' => $s->source]);
		self::assertTrue($columns->ok(), $columns->describe());
		$expected = [$s->plain, $s->relation]; $actual = array_column($columns->json()['columns'], 'id');
		sort($expected, SORT_NUMERIC); sort($actual, SORT_NUMERIC);
		self::assertSame($expected, $actual, 'Both admitted columns must return, regardless of native row order');
	}

	public function testQueriesSavedRulesAndCrossTableRelationWritesRefuseBeforeAnyNativeEffect(): void {
		$s = $this->scene;
		$this->actors->scope(WriteCellScene::OWNER, [$s->source]);
		$client = $this->client(WriteCellScene::OWNER);
		$before = TablesSchemaScene::snapshot();
		$requests = [
			['tables_list_rows', ['table_id' => $s->source, 'filter' => [[['column_id' => $s->relation, 'operator' => 'is-equal', 'value' => (string)$s->relatedRow]]]]],
			['tables_update_row', ['table_id' => $s->source, 'row_id' => $s->sourceRow, 'cells' => [['column_id' => $s->relation, 'value' => null]]]],
			['tables_create_table', ['title' => 'Must not be created']],
			['tables_update_table', ['table_id' => $s->destination, 'patch' => ['title' => 'Must not change']]],
			['tables_share_node', ['node_type' => 'table', 'node_id' => $s->destination, 'recipient' => ['type' => 'user', 'id' => WriteCellScene::READER], 'permissions' => ['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false]]],
		];
		foreach ($requests as [$tool, $args]) {
			$reply = $client->tool($tool, $args);
			self::assertTrue($reply->isError(), $reply->describe());
			self::assertSame($before, TablesSchemaScene::snapshot(), $tool . ' had an effect during refusal');
		}
		$s->configure([[['columnId' => $s->relation, 'operator' => 'is-equal', 'value' => (string)$s->relatedRow]]]);
		$before = TablesSchemaScene::snapshot();
		$reply = $client->tool('tables_list_rows', ['view_id' => $s->view]);
		self::assertTrue($reply->isError(), $reply->describe());
		self::assertSame($before, TablesSchemaScene::snapshot());
	}

	public function testRevocationBetweenPreviewAndConfirmBlocksRowsAndSchemaWithNoEffect(): void {
		$s = $this->scene;
		$client = $this->client(WriteCellScene::OWNER, 'bearer');
		foreach ([
			['tables_create_row', ['table_id' => $s->source, 'cells' => [['column_id' => $s->plain, 'value' => 'Approved row']]]],
			['tables_update_table', ['table_id' => $s->source, 'patch' => ['title' => 'Approved title']]],
		] as [$tool, $args]) {
			$this->actors->scope(WriteCellScene::OWNER, [$s->source]);
			$plan = $client->tool($tool, $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertIsString($plan->structured()['plan_state'] ?? null);
			$this->actors->scope(WriteCellScene::OWNER, []);
			$before = TablesSchemaScene::snapshot();
			$result = $client->tool($tool, $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($result->isError(), $result->describe());
			self::assertSame($before, TablesSchemaScene::snapshot());
		}
	}

	public function testViewOnlyParentSelectionNeverExpandsTheNativeTableAcl(): void {
		$s = $this->scene;
		$named = Server::get(NativeResourceEnumerator::class)->describe(WriteCellScene::READER, 'tables', [(string)$s->source]);
		self::assertSame((string)$s->source, $named[0]['id']);
		self::assertStringNotContainsString('Scope source visible', $named[0]['name']);
		$this->actors->scope(WriteCellScene::READER, [$s->source]);
		$client = $this->client(WriteCellScene::READER);
		$view = $client->tool('tables_list_rows', ['view_id' => $s->view]);
		self::assertTrue($view->ok(), $view->describe());
		self::assertSame([$s->plain], array_column($view->json()['rows'][0]['cells'], 'columnId'));
		self::assertTrue($client->tool('tables_list_rows', ['table_id' => $s->source])->isError());
		self::assertSame([], $client->tool('tables_list_tables')->json()['tables']);
	}

	public function testCreateOnlyViewCanBeSelectedAndWrittenWithoutBeingListedOrRead(): void {
		$s = $this->scene;
		$named = Server::get(NativeResourceEnumerator::class)->describe(WriteCellScene::VIEWER, 'tables', [(string)$s->source]);
		self::assertSame((string)$s->source, $named[0]['id']);
		self::assertStringNotContainsString('Scope source visible', $named[0]['name']);
		$this->actors->scope(WriteCellScene::VIEWER, [$s->source]);
		$client = $this->client(WriteCellScene::VIEWER);
		self::assertSame([], $client->tool('tables_list_views')->json()['views']);
		self::assertTrue($client->tool('tables_list_rows', ['view_id' => $s->view])->isError());
		$args = ['view_id' => $s->view, 'cells' => [['column_id' => $s->plain, 'value' => 'Create only native ACL']]];
		$plan = $client->tool('tables_create_row', $args);
		self::assertTrue($plan->ok(), $plan->describe());
		self::assertIsString($plan->structured()['plan_state'] ?? null);
		$reply = $client->tool('tables_create_row', $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan->structured()['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertGreaterThan(0, $reply->json()['target']['rowId']);
	}

	/** @param string $uid Fixture account. @param string $kind basic/bearer. @return McpClient Real stateless client. */
	private function client(string $uid, string $kind = 'basic'): McpClient { return new McpClient($kind === 'bearer' ? LoginFactory::bearer($uid) : LoginFactory::basic($uid)); }
}
