<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient};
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
			$this->assertSame([WriteCellScene::VIEWER], array_column($plan['losesAccess'], 'id'), json_encode($plan));
			$this->assertSame([['id' => $context, 'name' => 'TB-49b portal']], $plan['applications']);
			$receipt = $this->confirmed('tables_delete_view', ['view_id' => $view], $plan);
			$this->assertSame('deleted', $receipt['status'], json_encode($receipt));
			$this->assertCount(1, $receipt['notes'], 'Tables reported no error');
		} finally {
			$this->ocs('DELETE', "/contexts/$context");
		}
		$this->assertSame($this->rows, $this->stored());
		$this->assertSame([], array_column($this->api('GET', "/tables/$this->table/views"), 'id'));
		$this->assertTrue($this->client(WriteCellScene::VIEWER)->tool('tables_list_rows', ['view_id' => $view])->isError());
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

	/** @param list<array<string, mixed>> $rules its saved filter, all of them together @return int a new view of the table with both columns */
	private function view(array $rules): int {
		$view = (int)$this->api('POST', "/tables/$this->table/views", ['title' => 'TB-49b view', 'emoji' => null])['id'];
		$settings = array_map(static fn (int $id, int $order): array => ['columnId' => $id, 'order' => $order, 'readonly' => false, 'mandatory' => false], array_values($this->columns), [0, 1]);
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

	/** @param int $view view it shows @return int a new application of the owner */
	private function context(int $view): int {
		return (int)$this->ocs('POST', '/contexts', ['name' => 'TB-49b portal', 'iconName' => 'equalizer', 'description' => '', 'nodes' => [['id' => $view, 'type' => 1, 'permissions' => 1, 'order' => 0]]])['id'];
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

	/** @param string $method HTTP method @param string $path path below the OCS API @param array<string, mixed> $body JSON body @return array<string, mixed> the answer of Tables to the owner */
	private function ocs(string $method, string $path, array $body = []): array {
		return $this->request($method, '/ocs/v2.php/apps/tables/api/2' . $path, $body)['ocs']['data'];
	}

	/** @param string $method HTTP method @param string $path path on the server @param array<string, mixed> $body JSON body @return array<string|int, mixed> decoded answer */
	private function request(string $method, string $path, array $body): array {
		$response = Http::request($method, Http::BASE . $path, ['Authorization: ' . self::credential(WriteCellScene::OWNER)->authorization(),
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
