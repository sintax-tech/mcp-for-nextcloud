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
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient, ToolReply};
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * tables_create_rows against the real Tables app, over the production endpoint. Every test has its own table, made
 * through the API of Tables as its owner does, and reads the rows back through Tables itself. The two changes in the
 * middle of a call run it in its own process, where a listener of the native event sends the owner's request.
 */
#[Group('tables')]
final class McpTablesCreateRowsTest extends IntegrationTestCase {
	private const TOOL = 'tables_create_rows';

	/** @var array<string, Credential> one login per user for the whole class */
	private static array $credentials = [];
	private int $table;
	/** @var array{title:int, amount:int, code:int} columns of the table; "code" takes each value once */
	private array $columns;

	/** @return void runs only in a Tables cell; the owner has a new table and both users may create and read rows */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_TABLES') !== '1') {
			$this->markTestSkipped('Tables cell only (MCP_IT_WITH_TABLES=1)');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([WriteCellScene::OWNER, WriteCellScene::SHARED, WriteCellScene::VIEWER] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			$policy->setGrant($uid, 'tables', 'create', true);
			$policy->setGrant($uid, 'tables', 'read', true);
		}
		$this->table = (int)$this->api('POST', '/tables', ['title' => 'LT-4 ' . $this->name(), 'emoji' => null])['id'];
		$column = fn (array $fields): int => (int)$this->api('POST', "/tables/$this->table/columns", $fields + ['subtype' => 'line', 'mandatory' => false, 'description' => ''])['id'];
		$this->columns = [
			'title' => $column(['title' => 'Title', 'type' => 'text', 'mandatory' => true, 'textMaxLength' => 50]),
			'amount' => $column(['title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberDecimals' => 2, 'numberMin' => 0, 'numberMax' => 1000]),
			'code' => $column(['title' => 'Code', 'type' => 'text', 'textUnique' => true]),
		];
	}

	/** @return void removes the table of the test */
	protected function tearDown(): void {
		if (isset($this->table)) {
			$this->api('DELETE', "/tables/$this->table");
		}
		parent::tearDown();
	}

	/** @return void twenty rows, one plan and one confirmation, in the order given and with the values asked for */
	public function testTwentyRowsEnterATable(): void {
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(20)];
		$plan = $this->plan($arguments);
		$this->assertSame(20, $plan['count']);
		$this->assertSame(0, $plan['rowsInTable']);
		$this->assertSame([], $this->stored(), 'the plan writes nothing');
		$receipt = $this->confirmed($arguments, $plan);
		$this->assertSame(['total' => 20, 'applied' => 20, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertStored($receipt, range(1, 20));
	}

	/** @return void twenty rows through a view of the owner enter its table; the plan says that a row may not show in the view */
	public function testTwentyRowsEnterThroughAView(): void {
		$view = $this->view(['title', 'amount'], [[['columnId' => $this->columns['amount'], 'operator' => 'is-greater-than', 'value' => '10']]]);
		$arguments = ['view_id' => $view, 'rows' => $this->rows(20, false)];
		$plan = $this->plan($arguments);
		$this->assertNotSame([], $plan['notes']);
		$receipt = $this->confirmed($arguments, $plan);
		$this->assertSame(20, $receipt['batch']['applied'], json_encode($receipt));
		$this->assertStored($receipt, range(1, 20), false);
	}

	/** @return void a cell of the seventh row that Tables does not take refuses the list, names the row and writes nothing */
	public function testAnInvalidCellRefusesTheList(): void {
		$rows = $this->rows(20);
		$rows[6]['cells'][1]['value'] = 1000.01;
		$refused = $this->client()->tool(self::TOOL, ['table_id' => $this->table, 'rows' => $rows]);
		$this->assertTrue($refused->isError(), $refused->describe());
		$this->assertStringContainsString('rows[6]', $refused->text());
		$this->assertSame([], $this->stored());
	}

	/** @return void a column changed after the plan gives a new plan; the new one is accepted */
	public function testAColumnChangedAfterThePlanGivesANewPlan(): void {
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(3)];
		$plan = $this->plan($arguments);
		$this->api('PUT', '/columns/' . $this->columns['amount'], ['numberMax' => 500]);
		$again = $this->confirmed($arguments, $plan);
		$this->assertNewPlan($again, $plan, 0);
		$this->assertSame([], $this->stored());
		$this->assertSame(3, $this->confirmed($arguments, $again)['batch']['applied']);
	}

	/** @return void a share removed while the fourth row is stored ends the call there, and the receipt matches the table */
	public function testAccessRemovedMidwayStopsTheList(): void {
		$share = (int)$this->api('POST', '/shares', ['nodeId' => $this->table, 'nodeType' => 'table', 'receiver' => WriteCellScene::SHARED, 'receiverType' => 'user',
			'permissionRead' => true, 'permissionCreate' => true, 'permissionUpdate' => false])['id'];
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(10)];
		$receipt = $this->interrupted(WriteCellScene::SHARED, $arguments, 4, ['DELETE', "/shares/$share", []]);
		$this->assertSame(['total' => 10, 'applied' => 4, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 6], $receipt['batch'], json_encode($receipt));
		$this->assertNotSame('', $receipt['stopped']);
		$this->assertArrayNotHasKey('target', $receipt, 'the table is not named to who lost it');
		$this->assertStored($receipt, range(1, 4));
	}

	/** @return void the answer of a partial call is lost: its approval repeated writes nothing and the new plan has the current total; the missing rows then enter */
	public function testALostPartialAnswerIsNotRepeated(): void {
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(10, false)];
		$plan = $this->plan($arguments);
		$partial = $this->interrupted(WriteCellScene::OWNER, $arguments, 5, ['PUT', '/columns/' . $this->columns['amount'], ['numberMax' => 900]], $plan);
		$this->assertSame(['total' => 10, 'applied' => 5, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 5], $partial['batch'], json_encode($partial));
		$this->assertNewPlan($this->confirmed($arguments, $plan), $plan, 5);
		$this->assertCount(5, $this->stored());
		$missing = ['rows' => array_slice($arguments['rows'], 5)] + $arguments;
		$next = $this->plan($missing);
		$this->assertSame(5, $next['rowsInTable']);
		$this->assertSame(5, $this->confirmed($missing, $next)['batch']['applied']);
		$this->assertCount(10, $this->stored());
	}

	/** @return void the same approval sent again after it was used gives a new plan with the new total, and the rows are there once */
	public function testAnApprovalUsedTwiceInARowWritesOnce(): void {
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(6, false)];
		$plan = $this->plan($arguments);
		$this->assertSame(6, $this->confirmed($arguments, $plan)['batch']['applied']);
		$this->assertNewPlan($this->confirmed($arguments, $plan), $plan, 6);
		$this->assertCount(6, $this->stored());
	}

	/** @return void the same approval sent twice at the same time: the rows are there once, whichever call came first */
	public function testAnApprovalUsedTwiceAtOnceWritesOnce(): void {
		$arguments = ['table_id' => $this->table, 'rows' => $this->rows(6, false)];
		// Which call takes the lock changes from run to run, so one round would prove only one of the orders.
		for ($round = 1; $round <= 8; $round++) {
			$plan = $this->plan($arguments);
			$applied = 0;
			$answers = [];
			foreach ($this->together($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']]) as $reply) {
				$this->assertSame(200, $reply->status, $reply->describe());
				$applied += $reply->structured()['batch']['applied'] ?? 0;
				$answers[] = isset($reply->structured()['batch']) ? 'receipt' : ($reply->isError() ? 'refused' : 'new plan');
			}
			$this->observe('two approvals at once: ' . implode(' | ', $answers));
			$this->assertSame(6, $applied);
			$this->assertCount(6 * $round, $this->stored());
		}
	}

	/** @return void a value a unique column has, or gets twice in the list, refuses everything before the first write */
	public function testAUniqueValueIsRefusedBeforeWriting(): void {
		$first = ['table_id' => $this->table, 'rows' => $this->rows(1)];
		$this->confirmed($first, $this->plan($first));
		$rows = $this->rows(3);
		$taken = $this->client()->tool(self::TOOL, ['table_id' => $this->table, 'rows' => [$rows[1], $rows[0]]]);
		$twice = $this->client()->tool(self::TOOL, ['table_id' => $this->table, 'rows' => [$rows[1], $rows[2], $rows[1]]]);
		foreach ([[$taken, 'rows[1]'], [$twice, 'rows[2]']] as [$reply, $path]) {
			$this->assertTrue($reply->isError(), $reply->describe());
			$this->assertStringContainsString($path, $reply->text());
		}
		$this->assertCount(1, $this->stored());
	}

	/** @return void a user who may create through a view but not read the table is sent to the single tool */
	public function testAUserWhoCannotReadTheTableIsSentToTheSingleTool(): void {
		$ids = WriteCellScene::ids();
		$reply = $this->client(WriteCellScene::VIEWER)->tool(self::TOOL, ['view_id' => $ids['views']['write'], 'rows' => [['cells' => [['column_id' => $ids['columns']['title'], 'value' => 'LT-4']]]]]);
		$this->assertTrue($reply->isError(), $reply->describe());
		$this->assertStringContainsString('tables_create_row', $reply->text());
	}

	/** @return void who may add rows through a view but not read its table gets one answer for a taken and for a free unique value */
	public function testATakenUniqueValueIsNotDisclosedThroughAView(): void {
		$first = ['table_id' => $this->table, 'rows' => $this->rows(1)];
		$this->confirmed($first, $this->plan($first));
		$view = $this->view(['title', 'code']);
		$this->api('POST', '/shares', ['nodeId' => $view, 'nodeType' => 'view', 'receiver' => WriteCellScene::VIEWER, 'receiverType' => 'user',
			'permissionRead' => true, 'permissionCreate' => true, 'permissionUpdate' => false]);
		$answers = [];
		foreach (['code-1', 'free'] as $code) {
			$arguments = ['view_id' => $view, 'rows' => [['cells' => [['column_id' => $this->columns['title'], 'value' => 'New'], ['column_id' => $this->columns['code'], 'value' => $code]]]]];
			foreach ([[], ['confirm' => true, 'confirm_shared' => true, 'plan_state' => 'none']] as $confirmation) {
				$reply = $this->client(WriteCellScene::VIEWER)->tool(self::TOOL, $arguments + $confirmation);
				$this->assertTrue($reply->isError(), $reply->describe());
				$answers[] = $reply->text();
			}
		}
		$this->assertCount(1, array_unique($answers), json_encode($answers));
		$this->assertStringContainsString('tables_create_row', $answers[0]);
		$this->assertCount(1, $this->stored());
	}

	/** @return void values that differ in letter case only: twice in a list they are refused before writing; against a stored one Tables decides, as for one row */
	public function testUniqueValuesThatDifferInLetterCaseOnly(): void {
		$rows = $this->rows(3);
		$rows[2]['cells'][2]['value'] = 'CODE-2';
		$twice = $this->client()->tool(self::TOOL, ['table_id' => $this->table, 'rows' => $rows]);
		$this->assertTrue($twice->isError(), $twice->describe());
		$this->assertStringContainsString('rows[2]', $twice->text());
		$this->assertSame([], $this->stored());

		$first = ['table_id' => $this->table, 'rows' => $this->rows(1)];
		$this->confirmed($first, $this->plan($first));
		$cells = $this->rows(1)[0]['cells'];
		$cells[2]['value'] = 'CODE-1';
		$list = !$this->client()->tool(self::TOOL, ['table_id' => $this->table, 'rows' => [['cells' => $cells]]])->isError();
		$single = ['table_id' => $this->table, 'cells' => $cells];
		$plan = $this->client()->tool('tables_create_row', $single);
		$this->assertTrue($plan->ok(), $plan->describe());
		$written = $this->client()->tool('tables_create_row', $single + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		$this->assertSame(!$written->isError(), $list, 'the list and the single creation take the same values');
		$this->assertCount($list ? 2 : 1, $this->stored());
		$database = Server::get(IDBConnection::class);
		$collation = '';
		if ($database->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL) {
			$query = $database->executeQuery("SHOW FULL COLUMNS FROM `*PREFIX*tables_row_cells_text` LIKE 'value'");
			$collation = ', collation ' . ($query->fetch()['Collation'] ?? 'unknown');
			$query->closeCursor();
		}
		$this->observe('"code-1" stored, then "CODE-1": Tables ' . ($list ? 'takes it' : 'refuses it') . ' (' . $database->getDatabaseProvider() . $collation . ')');
	}

	/** @return void a unique value the view fills in by itself is found before writing: repeated in the list, or in the table */
	public function testAHiddenUniqueValueOfAViewIsRefusedBeforeWriting(): void {
		$view = $this->view(['title', 'amount'], [[['columnId' => $this->columns['code'], 'operator' => 'is-equal', 'value' => 'hidden-code']]]);
		$two = $this->client()->tool(self::TOOL, ['view_id' => $view, 'rows' => $this->rows(2, false)]);
		$this->assertTrue($two->isError(), $two->describe());
		$this->assertSame([], $this->stored());
		$one = ['view_id' => $view, 'rows' => $this->rows(1, false)];
		$this->assertSame(1, $this->confirmed($one, $this->plan($one))['batch']['applied']);
		$this->assertSame(['hidden-code'], array_column($this->stored(), $this->columns['code']));
		$again = $this->client()->tool(self::TOOL, $one);
		$this->assertTrue($again->isError(), $again->describe());
		$this->assertStringNotContainsString('hidden-code', $two->text() . $again->text());
		$this->assertCount(1, $this->stored());
	}

	/** @return void the MCP grant or scope an administrator takes away while the third row is stored ends the list there */
	public function testMcpAccessTakenAwayMidwayStopsTheList(): void {
		foreach (['grant', 'scope'] as $round => $access) {
			try {
				$receipt = $this->interrupted(WriteCellScene::OWNER, ['table_id' => $this->table, 'rows' => $this->rows(8, false)], 3, $access);
			} finally {
				Server::get(GrantPolicy::class)->setGrant(WriteCellScene::OWNER, 'tables', 'create', true);
				Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', WriteCellScene::OWNER, 'tables', null);
			}
			$this->assertSame(['total' => 8, 'applied' => 3, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 5], $receipt['batch'], json_encode($receipt));
			$this->assertNotSame('', $receipt['stopped']);
			$this->assertCount(3 * ($round + 1), $this->stored());
		}
	}

	/** @return void one, twenty and thirty rows fit the time of one call */
	public function testAListFitsTheTimeOfOneCall(): void {
		foreach ([1, 20, 30] as $count) {
			$arguments = ['table_id' => $this->table, 'rows' => $this->rows($count, false)];
			$started = hrtime(true);
			$plan = $this->plan($arguments);
			$planned = (hrtime(true) - $started) / 1e9;
			$started = hrtime(true);
			$receipt = $this->confirmed($arguments, $plan);
			$seconds = (hrtime(true) - $started) / 1e9;
			$this->observe(sprintf('%d rows over HTTP: plan %.2f s, confirmation %.2f s', $count, $planned, $seconds));
			$this->assertSame($count, $receipt['batch']['applied'], json_encode($receipt));
			$this->assertLessThan(BatchClock::WINDOW - BatchClock::RESERVE, $seconds);
		}
	}

	/** @param list<string> $columns names of the columns it shows @param list<mixed> $filter its saved rules @return int a new view of the table */
	private function view(array $columns, array $filter = []): int {
		$view = (int)$this->api('POST', "/tables/$this->table/views", ['title' => 'LT-4 view', 'emoji' => null])['id'];
		$settings = array_map(fn (string $name, int $order): array => ['columnId' => $this->columns[$name], 'order' => $order, 'readonly' => false, 'mandatory' => false], $columns, array_keys($columns));
		$this->api('PUT', "/views/$view", ['data' => ['columnSettings' => json_encode($settings, JSON_THROW_ON_ERROR)] + ($filter === [] ? [] : ['filter' => json_encode($filter, JSON_THROW_ON_ERROR)])]);
		return $view;
	}

	/** @param array<string, mixed> $arguments the list @return array<string, mixed> its plan */
	private function plan(array $arguments): array {
		$reply = $this->client()->tool(self::TOOL, $arguments);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertTrue($reply->structured()['requiresConfirmation'] ?? false, $reply->describe());
		return $reply->structured();
	}

	/** @param array<string, mixed> $arguments the list @param array<string, mixed> $plan the approved plan @return array<string, mixed> receipt or new plan */
	private function confirmed(array $arguments, array $plan): array {
		$reply = $this->client()->tool(self::TOOL, $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply->structured();
	}

	/**
	 * @param array<string, mixed> $answer what a confirmation answered
	 * @param array<string, mixed> $old the plan it approved
	 * @param int $total rows the table has now
	 */
	private function assertNewPlan(array $answer, array $old, int $total): void {
		$this->assertArrayNotHasKey('batch', $answer, json_encode($answer));
		$this->assertTrue($answer['requiresConfirmation'] ?? false, json_encode($answer));
		$this->assertNotSame($old['plan_state'], $answer['plan_state']);
		$this->assertSame($total, $answer['rowsInTable']);
	}

	/**
	 * One confirmed call in its own process, with a request of the owner sent right after Tables stored one of the rows.
	 *
	 * @param string $uid who creates the rows
	 * @param array<string, mixed> $arguments the list
	 * @param int $row the row after which the request goes, counted from one
	 * @param array{string, string, array<string, mixed>}|string $request method, path below the API and body; or the MCP access an administrator takes away then, 'grant' or 'scope'
	 * @param array<string, mixed>|null $plan the approved plan, null to ask for one
	 * @return array<string, mixed> the receipt
	 */
	private function interrupted(string $uid, array $arguments, int $row, array|string $request, ?array $plan = null): array {
		$plan ??= WriteActor::run($uid, 'call', ['tool' => self::TOOL, 'arguments' => $arguments])['structured'];
		$during = is_string($request) ? ['requests' => [], 'withdraw' => $request]
			: ['requests' => [[$request[0], '/index.php/apps/tables/api/1' . $request[1], $request[2]]]];
		$answer = WriteActor::run($uid, 'call', ['tool' => self::TOOL,
			'arguments' => $arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']],
			'during' => $during + ['row' => $row, 'authorization' => self::credential(WriteCellScene::OWNER)->authorization()]]);
		$this->assertFalse($answer['isError'], $answer['text']);
		$this->assertArrayHasKey('batch', $answer['structured'], $answer['text']);
		return $answer['structured'];
	}

	/** @param array<string, mixed> $arguments one confirmed call @return list<ToolReply> the answers to two of them sent at the same time */
	private function together(array $arguments): array {
		$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => self::TOOL, 'arguments' => $arguments]], JSON_THROW_ON_ERROR);
		$multi = curl_multi_init();
		$handles = [];
		foreach ([0, 1] as $i) {
			$handles[$i] = curl_init(Http::BASE . '/index.php/apps/mcp/');
			curl_setopt_array($handles[$i], [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_POSTFIELDS => $body,
				CURLOPT_HTTPHEADER => ['Authorization: ' . self::credential(WriteCellScene::OWNER)->authorization(), 'Content-Type: application/json', 'Accept: application/json, text/event-stream']]);
			curl_multi_add_handle($multi, $handles[$i]);
		}
		do {
			curl_multi_exec($multi, $running);
			curl_multi_select($multi, 0.2);
		} while ($running > 0);
		return array_map(static function (\CurlHandle $handle): ToolReply {
			$raw = (string)curl_multi_getcontent($handle);
			return new ToolReply((int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), json_decode($raw, true) ?? [], $raw);
		}, $handles);
	}

	/** @param int $count how many @param bool $codes whether each has its own code @return list<array{cells:list<array{column_id:int, value:mixed}>}> new rows */
	private function rows(int $count, bool $codes = true): array {
		return array_map(fn (int $i): array => ['cells' => [
			['column_id' => $this->columns['title'], 'value' => "Row $i"], ['column_id' => $this->columns['amount'], 'value' => $i + 0.25],
			...($codes ? [['column_id' => $this->columns['code'], 'value' => "code-$i"]] : []),
		]], range(1, $count));
	}

	/** @return array<int, array<int, mixed>> the rows Tables has, by id, each as its values by column, lowest id first */
	private function stored(): array {
		$rows = [];
		foreach (WriteActor::run(WriteCellScene::OWNER, 'native', ['table_id' => $this->table])['rows'] as $row) {
			$rows[$row['id']] = array_column($row['data'], 'value', 'columnId');
		}
		ksort($rows);
		return $rows;
	}

	/**
	 * The rows of the table are those of the receipt, created in the order of the list and with its values.
	 *
	 * @param array<string, mixed> $receipt batch receipt
	 * @param list<int> $numbers the rows that were created, as {@see self::rows()} counts them
	 * @param bool $codes whether each has its own code
	 */
	private function assertStored(array $receipt, array $numbers, bool $codes = true): void {
		$stored = $this->stored();
		$this->assertSame(array_keys($numbers), array_column($receipt['applied'], 'index'));
		$this->assertSame(array_keys($stored), array_column($receipt['applied'], 'rowId'), 'the order of the list is the order of creation');
		foreach (array_values($stored) as $position => $values) {
			$this->assertSame("Row $numbers[$position]", $values[$this->columns['title']]);
			$this->assertEqualsWithDelta($numbers[$position] + 0.25, $values[$this->columns['amount']], 0.001);
			$this->assertSame($codes ? "code-$numbers[$position]" : null, ($values[$this->columns['code']] ?? null) ?: null);
		}
	}

	/** @param string $method HTTP method @param string $path path below the Tables API @param array<string, mixed> $body JSON body @return array<string, mixed> the answer of Tables to the owner */
	private function api(string $method, string $path, array $body = []): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/tables/api/1' . $path, ['Authorization: ' . self::credential(WriteCellScene::OWNER)->authorization(),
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
