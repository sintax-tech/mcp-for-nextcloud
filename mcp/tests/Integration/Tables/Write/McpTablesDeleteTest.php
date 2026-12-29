<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Integration\ShareAccessApi;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient};
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * tables_delete_row, tables_delete_view and the total of tables_list_rows against the real Tables app, over the production
 * endpoint. Every test has its own table, made through the API of Tables as its owner does, and reads the result there.
 */
#[Group('tables')]
final class McpTablesDeleteTest extends IntegrationTestCase {
	/** @var array<string, Credential> one login per user for the whole class */
	private static array $credentials = [];
	private int $table;
	/** @var array{title:int, amount:int} columns of the table */
	private array $columns;
	/** @var list<int> its three rows: Row 1 with 1, Row 2 with 20 and Row 3 with 30 */
	private array $rows;
	/** @var list<string> API paths of what else the test created, removed at the end */
	private array $created = [];

	/** @return void runs only in a Tables cell whose version has the deletions; the owner has a new table with three rows */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_TABLES') !== '1') {
			$this->markTestSkipped('Tables cell only (MCP_IT_WITH_TABLES=1)');
		}
		if (!Server::get(TablesWriteCapabilities::class)->supports(TablesWriteCapabilities::DELETION)) {
			$this->markTestSkipped('This Tables version has no proven deletion API');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach (WriteCellScene::USERS as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			$policy->setGrant($uid, 'tables', 'delete', true);
			$policy->setGrant($uid, 'tables', 'read', true);
		}
		$this->table = (int)$this->api('POST', '/tables', ['title' => 'TB-49b ' . $this->name(), 'emoji' => null])['id'];
		$column = fn (array $fields): int => (int)$this->api('POST', "/tables/$this->table/columns", $fields + ['mandatory' => false, 'description' => ''])['id'];
		$this->columns = ['title' => $column(['title' => 'Title', 'type' => 'text', 'subtype' => 'line']), 'amount' => $column(['title' => 'Amount', 'type' => 'number', 'subtype' => ''])];
		$this->rows = array_map(fn (int $i, int $amount): int => $this->row($this->table, [$this->columns['title'] => "Row $i", $this->columns['amount'] => $amount]), [1, 2, 3], [1, 20, 30]);
	}

	/** @return void removes what the test created */
	protected function tearDown(): void {
		foreach (array_reverse($this->created) as $path) {
			$this->api('DELETE', $path);
		}
		if (isset($this->table)) {
			$this->api('DELETE', "/tables/$this->table");
		}
		parent::tearDown();
	}

	/** @return void the owner deletes one row and the others stay; the plan showed its values */
	public function testTheOwnerDeletesOneRow(): void {
		$arguments = ['table_id' => $this->table, 'row_id' => $this->rows[1]];
		$plan = $this->plan('tables_delete_row', $arguments);
		$this->assertSame(['Row 2', 20], array_map(static fn (mixed $v): mixed => is_float($v) ? (int)$v : $v, array_column($plan['values'], 'value')));
		$this->assertSame([$this->rows[0], $this->rows[1], $this->rows[2]], $this->stored(), 'the plan deletes nothing');
		$receipt = $this->confirmed('tables_delete_row', $arguments, $plan);
		$this->assertSame(['deleted', false], [$receipt['status'], $receipt['recoverable']], json_encode($receipt));
		$this->assertArrayNotHasKey('notes', $receipt, 'Tables reported no error');
		$this->assertSame([$this->rows[0], $this->rows[2]], $this->stored());
	}

	/** @return void through a view, a row outside its filter gets the answer of a row that does not exist, for its owner and for who only has the view */
	public function testThroughAViewARowOutsideTheFilterReadsAsMissing(): void {
		$view = $this->view([['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '10']]);
		$this->share('view', $view, WriteCellScene::EDITOR, ['permissionDelete' => true]);
		$answers = [];
		foreach ([WriteCellScene::OWNER, WriteCellScene::EDITOR] as $uid) {
			foreach ([$this->rows[0], 2000000000] as $row) {
				foreach ([[], ['confirm' => true, 'confirm_shared' => true, 'plan_state' => 'none']] as $confirmation) {
					$reply = $this->client($uid)->tool('tables_delete_row', ['view_id' => $view, 'row_id' => $row] + $confirmation);
					$this->assertTrue($reply->isError(), $reply->describe());
					$answers[] = $reply->text();
				}
			}
		}
		$this->assertCount(1, array_unique($answers), json_encode($answers));
		$arguments = ['view_id' => $view, 'row_id' => $this->rows[2]];
		$plan = $this->plan('tables_delete_row', $arguments, WriteCellScene::EDITOR);
		$this->assertTrue($plan['shared']);
		$this->assertSame('shared', $this->confirmed('tables_delete_row', $arguments, $plan, WriteCellScene::EDITOR)['scope']);
		$this->assertSame($this->rows, $this->stored());
		$this->assertSame('deleted', $this->confirmed('tables_delete_row', $arguments + ['confirm_shared' => true], $plan, WriteCellScene::EDITOR)['status']);
		$this->assertSame([$this->rows[0], $this->rows[1]], $this->stored());
	}

	/** @return void who may read and change the table but not delete is refused; so is a deletion whose permission went after the plan */
	public function testWithoutTheNativePermissionNothingIsDeleted(): void {
		$share = $this->share('table', $this->table, WriteCellScene::SHARED, ['permissionUpdate' => true]);
		$arguments = ['table_id' => $this->table, 'row_id' => $this->rows[0]];
		$refused = $this->client(WriteCellScene::SHARED)->tool('tables_delete_row', $arguments);
		$this->assertTrue($refused->isError(), $refused->describe());
		$this->api('PUT', "/shares/$share", ['permissionType' => 'delete', 'permissionValue' => true]);
		$plan = $this->plan('tables_delete_row', $arguments, WriteCellScene::SHARED);
		$this->api('PUT', "/shares/$share", ['permissionType' => 'delete', 'permissionValue' => false]);
		$late = $this->client(WriteCellScene::SHARED)->tool('tables_delete_row', $arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']]);
		$this->assertTrue($late->isError(), $late->describe());
		$this->assertSame($refused->text(), $late->text());
		$view = $this->view([]);
		$this->share('view', $view, WriteCellScene::VIEWER);
		$this->assertTrue($this->client(WriteCellScene::VIEWER)->tool('tables_delete_view', ['view_id' => $view])->isError());
		$this->assertSame($this->rows, $this->stored());
	}

	/** @return void a row changed after the plan is not deleted; the new plan shows the new value and works */
	public function testARowChangedAfterThePlanIsNotDeleted(): void {
		$arguments = ['table_id' => $this->table, 'row_id' => $this->rows[0]];
		$plan = $this->plan('tables_delete_row', $arguments);
		$this->api('PUT', '/rows/' . $this->rows[0], ['viewId' => null, 'data' => [(string)$this->columns['title'] => 'Changed']]);
		$again = $this->confirmed('tables_delete_row', $arguments, $plan);
		$this->assertTrue($again['requiresConfirmation'] ?? false, json_encode($again));
		$this->assertNotSame($plan['plan_state'], $again['plan_state']);
		$this->assertSame('Changed', $again['values'][0]['value']);
		$this->assertSame($this->rows, $this->stored());
		$this->assertSame('deleted', $this->confirmed('tables_delete_row', $arguments, $again)['status']);
	}

	/** @return void a column the view hides, changed with the same edit time, voids the plan; its value is never shown */
	public function testAHiddenColumnChangedInTheSameSecondKeepsTheRow(): void {
		$view = $this->view([], ['title']);
		$this->share('view', $view, WriteCellScene::EDITOR, ['permissionDelete' => true]);
		$arguments = ['view_id' => $view, 'row_id' => $this->rows[1]];
		$plan = $this->plan('tables_delete_row', $arguments, WriteCellScene::EDITOR);
		$this->assertSame([$this->columns['title']], array_column($plan['values'], 'columnId'));
		$same = $this->plan('tables_delete_row', $arguments, WriteCellScene::EDITOR);
		$this->assertSame($plan['plan_state'], $same['plan_state'], 'an unchanged row keeps its plan');
		$edited = $this->editTime($this->rows[1]);
		$this->api('PUT', '/rows/' . $this->rows[1], ['viewId' => null, 'data' => [(string)$this->columns['amount'] => 987654]]);
		$this->editTime($this->rows[1], $edited);
		$again = $this->confirmed('tables_delete_row', $arguments + ['confirm_shared' => true], $plan, WriteCellScene::EDITOR);
		$this->assertTrue($again['requiresConfirmation'] ?? false, json_encode($again));
		$this->assertNotSame($plan['plan_state'], $again['plan_state']);
		$this->assertStringNotContainsString('987654', json_encode($again));
		$this->assertSame($this->rows, $this->stored());
		$this->observe('hidden column changed at the same edit time ' . $edited . ': new plan, row kept');
	}

	/** @return void a table only its views were shared of: the rows each view shows are counted, not only the first one's */
	public function testEveryViewThatShowsTheRelationIsAsked(): void {
		$other = (int)$this->api('POST', '/tables', ['title' => 'TB-49b visits', 'emoji' => null])['id'];
		$this->created[] = "/tables/$other";
		$new = fn (array $fields): int => (int)$this->api('POST', "/tables/$other/columns", $fields + ['mandatory' => false, 'description' => ''])['id'];
		$kind = $new(['title' => 'Kind', 'type' => 'text', 'subtype' => 'line']);
		$client = $new(['title' => 'Client', 'type' => 'relation', 'subtype' => '',
			'customSettings' => ['relationType' => 'table', 'targetId' => $this->table, 'labelColumn' => $this->columns['title']]]);
		$this->row($other, [$kind => 'second', $client => $this->rows[0]]);
		$views = [];
		foreach (['first', 'second'] as $value) {
			$views[] = $view = $this->view([['columnId' => $kind, 'operator' => 'is-equal', 'value' => $value]], [$kind, $client], $other);
			$this->share('view', $view, WriteCellScene::EDITOR);
		}
		$this->share('table', $this->table, WriteCellScene::EDITOR, ['permissionDelete' => true]);
		$used = $this->plan('tables_delete_row', ['table_id' => $this->table, 'row_id' => $this->rows[0]], WriteCellScene::EDITOR)['usedBy'];
		$this->assertSame([['view', $views[1], $client, 1]], array_map(static fn (array $use): array => [$use['type'], $use['id'], $use['columnId'], $use['rows']], $used), json_encode($used));
	}

	/** @return void rows of another table that point to the row, and relations that use a view, are in the plan */
	public function testTheRelationsTheAccountSeesAreInThePlan(): void {
		$view = $this->view([]);
		$other = (int)$this->api('POST', '/tables', ['title' => 'TB-49b visits', 'emoji' => null])['id'];
		$this->created[] = "/tables/$other";
		$relation = fn (string $type, int $target): int => (int)$this->api('POST', "/tables/$other/columns", ['title' => "Client by $type", 'type' => 'relation', 'subtype' => '',
			'mandatory' => false, 'description' => '', 'customSettings' => ['relationType' => $type, 'targetId' => $target, 'labelColumn' => $this->columns['title']]])['id'];
		$byTable = $relation('table', $this->table);
		$byView = $relation('view', $view);
		$this->row($other, [$byTable => $this->rows[0]]);
		$this->row($other, [$byTable => $this->rows[0], $byView => $this->rows[0]]);
		$this->row($other, [$byTable => $this->rows[1]]);
		$used = $this->plan('tables_delete_row', ['table_id' => $this->table, 'row_id' => $this->rows[0]])['usedBy'];
		$this->assertSame([[$byTable, 2], [$byView, 1]], array_map(static fn (array $use): array => [$use['columnId'], $use['rows']], $used), json_encode($used));
		$this->assertSame([], $this->plan('tables_delete_row', ['table_id' => $this->table, 'row_id' => $this->rows[2]])['usedBy']);
		$this->assertSame([$byView], array_column($this->plan('tables_delete_view', ['view_id' => $view])['usedBy'], 'columnId'));
	}

	/** @return void deleting a view keeps the rows of the table; the plan names who loses access and the application that shows it */
	public function testDeletingAViewKeepsTheRows(): void {
		$view = $this->view([['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '10']]);
		$this->share('view', $view, WriteCellScene::VIEWER);
		$this->share('view', $view, WriteCellScene::READER);
		$this->share('table', $this->table, WriteCellScene::READER);
		$context = $this->context($view);
		try {
			$plan = $this->plan('tables_delete_view', ['view_id' => $view]);
			$access = array_column($plan['sharesRemoved'], 'access', 'id');
			ksort($access);
			$expected = [WriteCellScene::VIEWER => 'lost', WriteCellScene::READER => 'kept'];
			ksort($expected);
			$this->assertSame($expected, $access, json_encode($plan));
			$this->assertSame([['Amount', 'is-greater-than', '10']], array_map(static fn (array $rule): array => [$rule['column'], $rule['operator'], (string)$rule['value']], $plan['filter'][0]));
			$this->assertSame([['id' => $context, 'name' => 'TB-49b portal']], $plan['applications']);
			$this->assertSame('shared', $this->confirmed('tables_delete_view', ['view_id' => $view], $plan)['scope'], 'an own shared view asks as well');
			$receipt = $this->confirmed('tables_delete_view', ['view_id' => $view, 'confirm_shared' => true], $plan);
			$this->assertSame('deleted', $receipt['status'], json_encode($receipt));
			$this->assertCount(1, $receipt['notes'], 'Tables reported no error');
		} finally {
			$this->ocs('DELETE', "/contexts/$context");
		}
		$this->assertSame($this->rows, $this->stored());
		$this->assertSame([], array_column($this->api('GET', "/tables/$this->table/views"), 'id'));
		$this->assertTrue($this->client(WriteCellScene::VIEWER)->tool('tables_list_rows', ['view_id' => $view])->isError());
	}

	/** @return void a view with no share of its own asks the shared confirmation when somebody manages its table */
	public function testAViewOfASharedTableAsksTheSharedConfirmation(): void {
		$view = $this->view([]);
		$this->assertArrayNotHasKey('shared', $this->plan('tables_delete_view', ['view_id' => $view]), 'nobody else has it yet');
		$this->share('table', $this->table, WriteCellScene::SHARED, ['permissionManage' => true]);
		$this->assertTrue($this->client(WriteCellScene::SHARED)->tool('tables_list_rows', ['view_id' => $view])->ok(), 'the manager of the table opens the view');
		$plan = $this->plan('tables_delete_view', ['view_id' => $view]);
		$this->assertSame([[], true], [$plan['sharesRemoved'], $plan['shared'] ?? false], json_encode($plan));
		$this->assertSame('shared', $this->confirmed('tables_delete_view', ['view_id' => $view], $plan)['scope']);
		$this->assertSame([$view], array_column($this->api('GET', "/tables/$this->table/views"), 'id'));
		$this->assertSame('deleted', $this->confirmed('tables_delete_view', ['view_id' => $view, 'confirm_shared' => true], $plan)['status']);
		$this->observe('view without a share in a shared table: asked, then deleted');
	}

	/** @return void who opens the view only through an application counts, for the view and for a row; an application the owner cannot see counts without being named */
	public function testAccessThroughAnApplicationAsksTheSharedConfirmation(): void {
		$view = $this->view([]);
		$row = ['table_id' => $this->table, 'row_id' => $this->rows[0]];
		$this->assertArrayNotHasKey('shared', $this->plan('tables_delete_row', $row), 'nobody else has it yet');
		$context = $this->context($view);
		try {
			$this->api('POST', '/shares', ['nodeId' => $context, 'nodeType' => 'context', 'receiver' => WriteCellScene::VIEWER, 'receiverType' => 'user']);
			$this->assertTrue($this->client(WriteCellScene::VIEWER)->tool('tables_list_rows', ['view_id' => $view])->ok(), 'the application gives access');
			$plan = $this->plan('tables_delete_view', ['view_id' => $view]);
			$this->assertSame([[], [$context], true], [$plan['sharesRemoved'], array_column($plan['applications'], 'id'), $plan['shared'] ?? false], json_encode($plan));
			$this->assertSame('shared', $this->confirmed('tables_delete_view', ['view_id' => $view], $plan)['scope']);
			$plan = $this->plan('tables_delete_row', $row);
			$this->assertTrue($plan['shared'] ?? false, json_encode($plan));
			$this->assertSame('shared', $this->confirmed('tables_delete_row', $row, $plan)['scope']);
			$this->assertSame($this->rows, $this->stored());
			$this->assertSame('deleted', $this->confirmed('tables_delete_row', $row + ['confirm_shared' => true], $plan)['status']);
		} finally {
			$this->ocs('DELETE', "/contexts/$context");
		}
		$row['row_id'] = $this->rows[1];
		$this->assertArrayNotHasKey('shared', $this->plan('tables_delete_row', $row), 'the application is gone');
		// Another account that manages the table puts the view in its own application, then loses the share.
		$share = $this->share('table', $this->table, WriteCellScene::SHARED, ['permissionManage' => true]);
		$foreign = $this->context($view, WriteCellScene::SHARED);
		try {
			$this->api('DELETE', "/shares/$share");
			$plan = $this->plan('tables_delete_view', ['view_id' => $view]);
			$this->assertSame([[], true], [$plan['applications'], $plan['shared'] ?? false], json_encode($plan));
			$this->assertSame('shared', $this->confirmed('tables_delete_view', ['view_id' => $view], $plan)['scope']);
			$this->assertTrue($this->plan('tables_delete_row', $row)['shared'] ?? false);
		} finally {
			$this->ocs('DELETE', "/contexts/$foreign", [], WriteCellScene::SHARED);
		}
		$this->observe('access through an own and through a foreign application: asked for the view and for the row');
	}

	/** @return void an account limited to the table deletes its row although a sibling view relates to a table outside the limit */
	public function testASiblingViewOutsideTheScopeDoesNotBlockTheRow(): void {
		$other = (int)$this->api('POST', '/tables', ['title' => 'TB-49b outside', 'emoji' => null])['id'];
		$this->created[] = "/tables/$other";
		$label = (int)$this->api('POST', "/tables/$other/columns", ['title' => 'Label', 'type' => 'text', 'subtype' => 'line', 'mandatory' => false, 'description' => ''])['id'];
		$relation = (int)$this->api('POST', "/tables/$this->table/columns", ['title' => 'Outside', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '',
			'customSettings' => ['relationType' => 'table', 'targetId' => $other, 'labelColumn' => $label]])['id'];
		$sibling = $this->view([], ['title', $relation]);
		$scoped = $this->view([], ['title']);
		$scope = static fn (?array $tables) => Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', WriteCellScene::OWNER, 'tables', $tables);
		$scope([(string)$this->table]);
		try {
			$this->assertTrue($this->client()->tool('tables_delete_view', ['view_id' => $sibling])->isError(), 'the sibling itself stays closed');
			$arguments = ['view_id' => $scoped, 'row_id' => $this->rows[0]];
			$plan = $this->plan('tables_delete_row', $arguments);
			$this->assertArrayNotHasKey('shared', $plan, json_encode($plan));
			$this->assertSame('deleted', $this->confirmed('tables_delete_row', $arguments, $plan)['status']);
		} finally {
			$scope(null);
		}
		$this->observe('sibling view outside the scope: the row of the table in scope was deleted');
	}

	/** @return void permission to create on the parent table does not hide the view the account reads the relation through */
	public function testPermissionToCreateKeepsTheReadableView(): void {
		$other = (int)$this->api('POST', '/tables', ['title' => 'TB-49b visits', 'emoji' => null])['id'];
		$this->created[] = "/tables/$other";
		$client = (int)$this->api('POST', "/tables/$other/columns", ['title' => 'Client', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '',
			'customSettings' => ['relationType' => 'table', 'targetId' => $this->table, 'labelColumn' => $this->columns['title']]])['id'];
		$this->row($other, [$client => $this->rows[0]]);
		$view = $this->view([], [$client], $other);
		$this->share('view', $view, WriteCellScene::EDITOR);
		$this->share('table', $this->table, WriteCellScene::EDITOR, ['permissionDelete' => true]);
		$used = fn (): array => array_map(static fn (array $use): array => [$use['type'], $use['id'], $use['rows']],
			$this->plan('tables_delete_row', ['table_id' => $this->table, 'row_id' => $this->rows[0]], WriteCellScene::EDITOR)['usedBy']);
		$this->assertSame([['view', $view, 1]], $used());
		$this->share('table', $other, WriteCellScene::EDITOR, ['permissionRead' => false, 'permissionCreate' => true]);
		$this->assertTrue($this->client(WriteCellScene::EDITOR)->tool('tables_list_rows', ['table_id' => $other])->isError(), 'create does not read the rows');
		$this->assertSame([['view', $view, 1]], $used());
		$this->observe('permission to create on the table: the readable view is still in the plan');
	}

	/** @return void the total is the one Tables shows for the table and for the view, whatever the call filters; without asking there is none */
	public function testTheTotalIsTheOneTablesShows(): void {
		$view = $this->view([['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '10']]);
		$empty = $this->view([['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '1000']]);
		foreach ([['table_id' => $this->table], ['view_id' => $view], ['view_id' => $empty]] as $target) {
			$shown = isset($target['view_id']) ? $this->api('GET', '/views/' . $target['view_id'])['rowsCount'] : $this->api('GET', "/tables/$this->table")['rowsCount'];
			$filter = ['limit' => 1, 'filter' => [[['column_id' => $this->columns['title'], 'operator' => 'is-equal', 'value' => 'Row 3']]]];
			$reply = $this->client()->tool('tables_list_rows', $target + $filter + ['include_total' => true]);
			$this->assertTrue($reply->ok(), $reply->describe());
			$answer = json_decode($reply->text(), true, 512, JSON_THROW_ON_ERROR);
			$this->assertSame($shown, $answer['total'], $reply->describe());
			$this->observe(json_encode(array_keys($target)) . ' total ' . $answer['total'] . ', Tables shows ' . $shown);
			$plain = json_decode($this->client()->tool('tables_list_rows', $target + $filter)->text(), true, 512, JSON_THROW_ON_ERROR);
			$this->assertSame($plain, array_diff_key($answer, ['total' => 1]));
		}
		$this->share('view', $view, WriteCellScene::VIEWER);
		$shared = json_decode($this->client(WriteCellScene::VIEWER)->tool('tables_list_rows', ['view_id' => $view, 'include_total' => true])->text(), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame(2, $shared['total'], 'only the rows of the view');
	}

	/** @return void Verifies direct share privacy, stable identity, partial patches and native row filtering on Tables 2.5.0. */
	public function testTb49cUpdatesOnlyOnePermissionOnAFilteredView(): void {
		$this->requireShareTools();
		$capabilities = Server::get(TablesWriteCapabilities::class);
		self::assertTrue($capabilities->supports(ShareAccessApi::LIST));
		self::assertTrue($capabilities->supports(ShareAccessApi::UPDATE));
		$policy = Server::get(GrantPolicy::class);
		$grants = [];
		foreach ([WriteCellScene::OWNER, WriteCellScene::EDITOR] as $uid) {
			$grants[$uid] = $policy->granted($uid, 'tables', 'share');
			$policy->setGrant($uid, 'tables', 'share', true);
		}
		try {
			$view = $this->view([['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '10']]);
			$editable = $this->share('view', $view, WriteCellScene::EDITOR, ['permissionCreate' => true]);
			$hidden = $this->share('view', $view, WriteCellScene::READER);
			$node = ['node_type' => 'view', 'node_id' => $view];
			$owner = $this->client()->tool('tables_list_shares', $node);
			self::assertTrue($owner->ok(), $owner->describe());
			self::assertSame([$editable, $hidden], array_column($owner->json()['shares'], 'id'));
			$editor = $this->client(WriteCellScene::EDITOR);
			$visible = $editor->tool('tables_list_shares', $node);
			self::assertTrue($visible->ok(), $visible->describe());
			self::assertSame([$editable], array_column($visible->json()['shares'], 'id'));
			$args = $node + ['share_id' => $editable, 'patch' => ['update' => true]];
			self::assertTrue($editor->tool('tables_update_share', $args)->isError());
			$before = array_column($this->api('GET', "/views/$view/shares"), null, 'id');
			$plan = $this->plan('tables_update_share', $args);
			self::assertSame('TB-49b view', $plan['target']['title']);
			self::assertTrue($plan['shared']);
			$asked = $this->confirmed('tables_update_share', $args, $plan);
			self::assertTrue($asked['requiresConfirmation']);
			self::assertStringContainsString('increases the recipient', $asked['message']);
			self::assertSame($before, array_column($this->api('GET', "/views/$view/shares"), null, 'id'));
			$done = $this->confirmed('tables_update_share', $args + ['confirm_shared' => true], $plan);
			self::assertSame('observed', $done['status'], json_encode($done));
			self::assertSame($editable, $done['observed']['id']);
			$after = array_column($this->api('GET', "/views/$view/shares"), null, 'id');
			self::assertSame($before[$hidden], $after[$hidden]);
			self::assertTrue((bool)$after[$editable]['permissionUpdate']);
			foreach (['permissionRead', 'permissionCreate', 'permissionDelete', 'permissionManage'] as $bit) {
				self::assertSame($before[$editable][$bit], $after[$editable][$bit], $bit);
			}
			$rows = $editor->tool('tables_list_rows', ['view_id' => $view]);
			self::assertTrue($rows->ok(), $rows->describe());
			self::assertEqualsCanonicalizing(array_slice($this->rows, 1), array_column($rows->json()['rows'], 'id'));
			self::assertTrue($editor->tool('tables_list_rows', ['table_id' => $this->table])->isError());
			$readOff = $node + ['share_id' => $editable, 'patch' => ['read' => false]];
			$implied = $this->plan('tables_update_share', $readOff);
			self::assertFalse($implied['after']['permissions']['read']);
			self::assertTrue($implied['after']['effectivePermissions']['read']);
			$receipt = $this->confirmed('tables_update_share', $readOff, $implied);
			self::assertSame('observed', $receipt['status']);
			self::assertTrue($receipt['observed']['effectivePermissions']['read']);
			self::assertTrue($editor->tool('tables_list_rows', ['view_id' => $view])->ok());

			$manage = $node + ['share_id' => $editable, 'patch' => ['manage' => true]];
			$implied = $this->plan('tables_update_share', $manage);
			self::assertSame(['read' => true, 'create' => true, 'update' => true, 'delete' => true, 'manage' => true], $implied['after']['effectivePermissions']);
		} finally {
			foreach ($grants as $uid => $grant) $policy->setGrant($uid, 'tables', 'share', $grant);
		}
	}

	/** @return void A manager of a table owned by someone else must also approve access reductions. */
	public function testTb49cDelegatedManagerConfirmsADecrease(): void {
		$this->requireShareTools();
		$policy = Server::get(GrantPolicy::class);
		$uid = WriteCellScene::EDITOR;
		$grant = $policy->granted($uid, 'tables', 'share');
		$policy->setGrant($uid, 'tables', 'share', true);
		try {
			$this->share('table', $this->table, $uid, ['permissionManage' => true]);
			$share = $this->share('table', $this->table, WriteCellScene::READER);
			$args = ['node_type' => 'table', 'node_id' => $this->table, 'share_id' => $share, 'patch' => ['read' => false]];
			$plan = $this->plan('tables_update_share', $args, $uid);
			self::assertTrue($plan['shared']);
			$asked = $this->confirmed('tables_update_share', $args, $plan, $uid);
			self::assertTrue($asked['requiresConfirmation']);
			$before = array_column($this->api('GET', "/tables/$this->table/shares"), null, 'id');
			self::assertTrue((bool)$before[$share]['permissionRead']);
			$receipt = $this->confirmed('tables_update_share', $args + ['confirm_shared' => true], $plan, $uid);
			self::assertSame('observed', $receipt['status'], json_encode($receipt));
			self::assertFalse($receipt['observed']['effectivePermissions']['read']);
		} finally {
			$policy->setGrant($uid, 'tables', 'share', $grant);
		}
	}

	/** @return void skips the test outside the cell whose Tables has the direct share tools */
	private function requireShareTools(): void {
		if (Server::get(TablesWriteCapabilities::class)->profile() === null || Server::get(\OCP\App\IAppManager::class)->getAppVersion('tables') !== ShareAccessApi::VERSION) {
			self::markTestSkipped('The direct share tools require the pinned Tables 2.5.0 profile.');
		}
	}

	/** @param string $tool tool @param array<string, mixed> $arguments its arguments @param string $uid who asks @return array<string, mixed> the plan */
	private function plan(string $tool, array $arguments, string $uid = WriteCellScene::OWNER): array {
		$reply = $this->client($uid)->tool($tool, $arguments);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertTrue($reply->structured()['requiresConfirmation'] ?? false, $reply->describe());
		return $reply->structured();
	}

	/** @param string $tool tool @param array<string, mixed> $arguments its arguments @param array<string, mixed> $plan the approved plan @param string $uid who confirms @return array<string, mixed> receipt, new plan or shared question */
	private function confirmed(string $tool, array $arguments, array $plan, string $uid = WriteCellScene::OWNER): array {
		$reply = $this->client($uid)->tool($tool, $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply->structured() ?: json_decode($reply->text(), true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param list<array<string, mixed>> $rules its saved filter, all of them together @param list<int|string> $columns ids, or names of the columns of the table @param int|null $table its table, null for the one of the test @return int a new view */
	private function view(array $rules, array $columns = ['title', 'amount'], ?int $table = null): int {
		$view = (int)$this->api('POST', "/tables/" . ($table ?? $this->table) . "/views", ['title' => 'TB-49b view', 'emoji' => null])['id'];
		$settings = array_map(fn (int|string $id, int $order): array => ['columnId' => $this->columns[$id] ?? $id, 'order' => $order, 'readonly' => false, 'mandatory' => false], $columns, array_keys($columns));
		$this->api('PUT', "/views/$view", ['data' => ['columnSettings' => json_encode($settings, JSON_THROW_ON_ERROR)] + ($rules === [] ? [] : ['filter' => json_encode([$rules], JSON_THROW_ON_ERROR)])]);
		return $view;
	}

	/** @param int $table table @param array<int, mixed> $data values by column @return int a new row */
	private function row(int $table, array $data): int {
		return (int)$this->api('POST', "/tables/$table/rows", ['data' => $data])['id'];
	}

	/** @param string $type table or view @param int $id node @param string $uid who receives it @param array<string, bool> $more permissions besides reading @return int the share */
	private function share(string $type, int $id, string $uid, array $more = []): int {
		return (int)$this->api('POST', '/shares', $more + ['nodeId' => $id, 'nodeType' => $type, 'receiver' => $uid, 'receiverType' => 'user',
			'permissionRead' => true, 'permissionCreate' => false, 'permissionUpdate' => false])['id'];
	}

	/** @param int $view view it shows @param string $uid who makes it @return int a new application */
	private function context(int $view, string $uid = WriteCellScene::OWNER): int {
		return (int)$this->ocs('POST', '/contexts', ['name' => 'TB-49b portal', 'iconName' => 'equalizer', 'description' => '', 'nodes' => [['id' => $view, 'type' => 1, 'permissions' => 1, 'order' => 0]]], $uid)['id'];
	}

	/** @param int $row row @param string|null $set time to put back, null to only read it @return string when Tables says it was last edited */
	private function editTime(int $row, ?string $set = null): string {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$where = $query->expr()->eq('id', $query->createNamedParameter($row, IQueryBuilder::PARAM_INT));
		if ($set !== null) {
			$query->update('tables_row_sleeves')->set('last_edit_at', $query->createNamedParameter($set))->where($where)->executeStatement();
			return $set;
		}
		$result = $query->select('last_edit_at')->from('tables_row_sleeves')->where($where)->executeQuery();
		$time = (string)$result->fetchOne();
		$result->closeCursor();
		return $time;
	}

	/** @return list<int> the ids of the rows Tables has in the table */
	private function stored(): array {
		$ids = array_column($this->api('GET', "/tables/$this->table/rows"), 'id');
		sort($ids);
		return $ids;
	}

	/** @param string $method HTTP method @param string $path path below the first API @param array<string, mixed> $body JSON body @return array<string|int, mixed> the answer of Tables to the owner */
	private function api(string $method, string $path, array $body = []): array {
		return $this->request($method, '/index.php/apps/tables/api/1' . $path, $body);
	}

	/** @param string $method HTTP method @param string $path path below the OCS API @param array<string, mixed> $body JSON body @param string $uid who asks @return array<string, mixed> the answer of Tables */
	private function ocs(string $method, string $path, array $body = [], string $uid = WriteCellScene::OWNER): array {
		return $this->request($method, '/ocs/v2.php/apps/tables/api/2' . $path, $body, $uid)['ocs']['data'];
	}

	/** @param string $method HTTP method @param string $path path on the server @param array<string, mixed> $body JSON body @param string $uid who asks @return array<string|int, mixed> decoded answer */
	private function request(string $method, string $path, array $body, string $uid = WriteCellScene::OWNER): array {
		$response = Http::request($method, Http::BASE . $path, ['Authorization: ' . self::credential($uid)->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], "$method $path: {$response['body']}");
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param string $uid user @return McpClient their client over the production endpoint */
	private function client(string $uid = WriteCellScene::OWNER): McpClient {
		return new McpClient(self::credential($uid));
	}

	/** @param string $uid user @return Credential their app password */
	private static function credential(string $uid): Credential {
		return self::$credentials[$uid] ??= LoginFactory::basic($uid);
	}

	/** @param string $line what this run measured @return void adds it to the observations the harness collects */
	private function observe(string $line): void {
		file_put_contents('/tmp/mcp-it-observations.txt', '[' . self::class . '] ' . $line . "\n", FILE_APPEND);
	}
}
