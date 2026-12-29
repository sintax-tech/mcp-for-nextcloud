<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\{Http, ToolReply};
use OCP\Files\File;
use OCP\Server;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * tables_import_file against the real Tables and Files apps, over the production endpoint. The rows are read back through
 * Tables, and a second table filled by the request of the Tables screen says what its own import makes of the same file.
 */
#[Group('tables')]
final class McpTablesImportFileTest extends ExclusionTestCase {
	private const TOOL = 'tables_import_file';
	private const OWNER = WriteCellScene::OWNER;
	private const TITLES = ['Title', 'Amount', 'Day', 'Status', 'Remarks'];
	/** Serial number of 2026-01-01 in a spreadsheet. */
	private const NEW_YEAR = 46023;

	private int $table;
	/** @var array<string, int> columns of the table, by title */
	private array $columns;

	/** @return void runs only in a Tables cell; the owner has a new table and may import into it */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_TABLES') !== '1') {
			$this->markTestSkipped('Tables cell only (MCP_IT_WITH_TABLES=1)');
		}
		if (self::offered() === ($this->name() === 'testAnOlderTablesDoesNotOfferIt')) {
			$this->markTestSkipped('Not for Tables ' . getenv('MCP_IT_TABLES_VERSION'));
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setEligible(self::OWNER, true);
		$policy->setConnected(self::OWNER, true);
		foreach (['tables' => ['read', 'import_file'], 'files' => ['read']] as $module => $operations) {
			foreach ($operations as $operation) {
				$policy->setGrant(self::OWNER, $module, $operation, true);
			}
		}
		$this->later(fn () => $this->deleteQuietly(self::OWNER, $this->run));
		[$this->table, $this->columns] = $this->newTable();
	}

	/** @return bool whether the release of this cell has the importer that was read */
	private static function offered(): bool {
		return in_array(getenv('MCP_IT_TABLES_VERSION'), ['2.4.0', '2.5.0'], true);
	}

	/** @return void a release whose importer adds the columns it was told to leave out does not have the tool */
	public function testAnOlderTablesDoesNotOfferIt(): void {
		$reply = $this->call('/any.csv');
		$this->assertFalse($reply->ok(), $reply->describe());
		$this->assertStringContainsString('Unknown tool', $reply->describe());
	}

	/** @return void fifty rows of a CSV: the plan writes nothing, the counts match and every value is the one of the file */
	public function testFiftyRowsOfACsvEnter(): void {
		$rows = [];
		for ($number = 1; $number <= 50; $number++) {
			$rows[] = ["Row $number", $number + 0.5, self::day($number), $number % 2 ? 'Open' : 'Done', 'left out'];
		}
		$this->assertFiftyEnter('fifty.csv', SheetFile::csv([self::TITLES, ...$rows]));
	}

	/** @return void the same fifty rows from an XLSX, whose days are numbers shown as dates */
	public function testFiftyRowsOfAnXlsxEnter(): void {
		$rows = [];
		for ($number = 1; $number <= 50; $number++) {
			$rows[] = ["Row $number", $number + 0.5, self::NEW_YEAR + $number, $number % 2 ? 'Open' : 'Done', 'left out'];
		}
		$this->assertFiftyEnter('fifty.xlsx', SheetFile::xlsx([self::TITLES, ...$rows], [2]));
	}

	/** @return void a column of row ids is refused before writing, and the row it names stays as it was */
	public function testAColumnOfRowIdsIsRefused(): void {
		$this->imported($this->put('first.csv', SheetFile::csv([['Title'], ['Original']])));
		$before = $this->stored($this->table);
		$reply = $this->call($this->put('ids.csv', SheetFile::csv([['ID', 'Title'], [array_key_first($before), 'Replaced']])));
		$this->assertTrue($reply->isError(), $reply->describe());
		$this->assertSame($before, $this->stored($this->table));
	}

	/** @return void a line Tables does not take is named in the plan and in the receipt, and the others enter */
	public function testAnInvalidLineIsReportedAndTheOthersEnter(): void {
		$path = $this->put('one-bad.csv', SheetFile::csv([['Title', 'Amount'], ['First', 1], ['Too much', 5000], ['Third', 3]]));
		$plan = $this->plan($path);
		$this->assertSame(['inFile' => 3, 'toAdd' => 2, 'toSkip' => 1, 'withoutData' => 0, 'inTable' => 0], $plan['rows']);
		$this->assertSame([3], array_column($plan['skipped'], 'line'));
		$receipt = $this->confirmed($path, $plan);
		$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 1, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame([1], array_column($receipt['failed'], 'index'));
		$this->assertSame(['First', 'Third'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void dates, numbers with a comma, selections and formulas are stored as the import of the Tables screen stores them, and the plan showed those values */
	public function testValuesEnterAsInTheImportOfTheScreen(): void {
		$titles = array_slice(self::TITLES, 0, 4);
		$path = $this->put('values.csv', SheetFile::csv([$titles,
			['Comma', '12,5', '2026-12-31', 'Open'], ['Thousands', '1.234,5', '31.12.2026', 'done'], ['Month first', '7', '12/31/2026', 'Unknown'],
			['Day first', '8', '31/12/2026', 'Done'], ['Decimals', '7.129', '', ''], ['Words', 'ten', 'tomorrow-ish', ''], ['=1+1', '=2+3', '', 'Open'], ['', '9', '2026-01-02', 'Open'],
		]));
		[$twin, $twinColumns] = $this->newTable();
		$config = array_map(static fn (string $title): array => ['action' => 'exist', 'existColumn' => ['id' => $twinColumns[$title], 'label' => $title]], $titles);
		$screen = $this->api('POST', "/v2/import/table/$twin", ['path' => $path, 'createMissingColumns' => false, 'columnsConfig' => $config]);
		$expected = $this->byTitle($twin, $twinColumns);
		$this->assertNotSame([], $expected, json_encode($screen));

		$plan = $this->plan($path);
		$receipt = $this->confirmed($path, $plan);
		$this->observe('values: ' . json_encode(['screen' => $screen, 'stored' => $expected, 'differences' => $plan['differences'], 'skipped' => $plan['skipped']], JSON_UNESCAPED_UNICODE));
		$this->assertSame($expected, $this->byTitle($this->table, $this->columns));
		$this->assertSame(count($expected), $plan['rows']['toAdd']);
		$this->assertSame([count($expected), 8 - count($expected), 0], [$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['uncertain']], json_encode($receipt));
		$changed = array_column(array_filter($plan['differences'], static fn (array $found): bool => $found['kind'] === 'changed'), 'examples', 'column');
		$this->assertSame(['12', '1.23', '7.13'], array_column($changed['Amount'], 'stored'));
		$this->assertSame([12, 1.23, 7.13], [$expected[0]['Amount'], $expected[1]['Amount'], $expected[4]['Amount']]);
	}

	/** @return void a file excluded from MCP is as good as missing, before the plan and after it; so is one shared without download */
	public function testAFileOutOfReachIsRefused(): void {
		$path = $this->put('secret.csv', SheetFile::csv([['Title'], ['Hidden']]));
		$plan = $this->plan($path);
		$this->exclude();
		$this->tag($this->node(self::OWNER, $path));
		$missing = $this->call("/$this->run/none.csv");
		foreach ([[], ['confirm' => true, 'plan_state' => $plan['plan_state']]] as $confirmation) {
			$reply = $this->call($path, $confirmation);
			$this->assertTrue($reply->isError(), $reply->describe());
			$this->assertSame(str_replace('none.csv', 'secret.csv', $missing->text()), $reply->text());
		}

		$shared = $this->ensureFolder(self::ALICE, $this->run)->newFile("no-download-$this->run.csv", SheetFile::csv([['Title'], ['View only']]));
		$share = Server::get(IManager::class)->getShareById($this->shareToUser($shared, self::ALICE, self::OWNER)->getFullId());
		$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', false));
		Server::get(IManager::class)->updateShare($share);
		$reply = $this->call('/' . $shared->getName());
		$this->assertTrue($reply->isError(), $reply->describe());
		$this->assertStringNotContainsString('View only', $reply->text());
		$this->assertSame([], $this->stored($this->table));
	}

	/** @return void a file changed after the plan, and an approval used twice, both answer with a new plan and write nothing */
	public function testAnOldApprovalIsNotUsed(): void {
		$path = $this->put('changing.csv', SheetFile::csv([['Title'], ['Before']]));
		$plan = $this->plan($path);
		$this->put('changing.csv', SheetFile::csv([['Title'], ['After!']]));
		$next = $this->confirmed($path, $plan);
		$this->assertTrue($next['requiresConfirmation'] ?? false, json_encode($next));
		$this->assertNotSame($plan['plan_state'], $next['plan_state']);
		$this->assertSame([], $this->stored($this->table));

		$this->assertSame(1, $this->confirmed($path, $next)['batch']['applied']);
		$again = $this->confirmed($path, $next);
		$this->assertTrue($again['requiresConfirmation'] ?? false, json_encode($again));
		$this->assertSame(['After!'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void a table shared with someone asks for the second agreement before it gets the rows */
	public function testASharedTableAsksAgain(): void {
		$this->api('POST', '/api/1/shares', ['nodeId' => $this->table, 'nodeType' => 'table', 'receiver' => WriteCellScene::READER, 'receiverType' => 'user', 'permissionRead' => true]);
		$path = $this->put('shared.csv', SheetFile::csv([['Title'], ['For all']]));
		$plan = $this->plan($path);
		$this->assertTrue($plan['shared'] ?? false, json_encode($plan));
		$this->confirmed($path, $plan);
		$this->assertSame([], $this->stored($this->table));
		$this->assertSame(1, $this->confirmed($path, $plan, ['confirm_shared' => true])['batch']['applied']);
	}

	/** @return void without either grant the tool is not offered */
	public function testBothGrantsAreNeeded(): void {
		$policy = Server::get(GrantPolicy::class);
		$path = $this->put('grants.csv', SheetFile::csv([['Title'], ['Never']]));
		foreach ([['tables', 'import_file'], ['files', 'read']] as [$module, $operation]) {
			$policy->setGrant(self::OWNER, $module, $operation, false);
			$this->assertFalse($this->call($path)->ok(), "$module.$operation");
			$policy->setGrant(self::OWNER, $module, $operation, true);
		}
		$this->assertTrue($this->call($path)->ok());
	}

	/** @param string $name file name @param string $content fifty rows @return void imports them and compares counts and values */
	private function assertFiftyEnter(string $name, string $content): void {
		$path = $this->put($name, $content);
		$plan = $this->plan($path);
		$this->assertSame(['inFile' => 50, 'toAdd' => 50, 'toSkip' => 0, 'withoutData' => 0, 'inTable' => 0], $plan['rows']);
		$this->assertSame(['Remarks'], array_column($plan['ignored'], 'title'));
		$this->assertCount(5, $plan['sample']);
		$this->assertSame([], $plan['differences']);
		$this->assertSame([], $this->stored($this->table), 'the plan writes nothing');
		$receipt = $this->confirmed($path, $plan);
		$this->assertSame(['total' => 50, 'applied' => 50, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame(50, $receipt['rowsInTable']);
		$stored = $this->byTitle($this->table, $this->columns);
		$this->assertCount(50, $stored);
		foreach ($stored as $index => $row) {
			$number = $index + 1;
			$this->assertSame(["Row $number", self::day($number), $number % 2 ? 1 : 2], [$row['Title'], $row['Day'], $row['Status']]);
			$this->assertEqualsWithDelta($number + 0.5, $row['Amount'], 1e-9);
		}
		$this->assertCount(4, $this->api('GET', "/api/1/tables/$this->table/columns"), 'no column is created');
	}

	/** @param int $number line @return string that many days after 2026-01-01 */
	private static function day(int $number): string {
		return (new \DateTimeImmutable('2026-01-01'))->modify("+$number days")->format('Y-m-d');
	}

	/** @return array{int, array<string, int>} a table of the owner, removed after the test, and its columns by title */
	private function newTable(): array {
		$table = (int)$this->api('POST', '/api/1/tables', ['title' => 'TB-49e ' . $this->run, 'emoji' => null])['id'];
		$this->later(fn () => $this->api('DELETE', "/api/1/tables/$table"));
		$options = json_encode([['id' => 1, 'label' => 'Open'], ['id' => 2, 'label' => 'Done']], JSON_THROW_ON_ERROR);
		$columns = [];
		foreach ([['title' => 'Title', 'type' => 'text', 'subtype' => 'line', 'mandatory' => true], ['title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberDecimals' => 2, 'numberMin' => 0, 'numberMax' => 1000],
			['title' => 'Day', 'type' => 'datetime', 'subtype' => 'date'], ['title' => 'Status', 'type' => 'selection', 'subtype' => '', 'selectionOptions' => $options]] as $column) {
			$columns[$column['title']] = (int)$this->api('POST', "/api/1/tables/$table/columns", $column + ['mandatory' => false, 'description' => ''])['id'];
		}
		return [$table, $columns];
	}

	/** @param string $name file name @param string $content bytes @return string path of the owner's file, written or replaced */
	private function put(string $name, string $content): string {
		$folder = $this->ensureFolder(self::OWNER, $this->run);
		$file = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFile($name);
		$this->assertInstanceOf(File::class, $file);
		$file->putContent($content);
		return "/$this->run/$name";
	}

	/** @param string $path file @param array<string, mixed> $more further arguments @return ToolReply answer of the tool */
	private function call(string $path, array $more = []): ToolReply {
		return $this->mcp(self::OWNER)->tool(self::TOOL, ['table_id' => $this->table, 'path' => $path] + $more);
	}

	/** @param string $path file @return array<string, mixed> its plan */
	private function plan(string $path): array {
		$reply = $this->call($path);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertTrue($reply->structured()['requiresConfirmation'] ?? false, $reply->describe());
		return $reply->structured();
	}

	/** @param string $path file @param array<string, mixed> $plan approved plan @param array<string, mixed> $more further arguments @return array<string, mixed> receipt, or the new plan */
	private function confirmed(string $path, array $plan, array $more = []): array {
		$reply = $this->call($path, ['confirm' => true, 'plan_state' => $plan['plan_state']] + $more);
		$this->assertSame(200, $reply->status, $reply->describe());
		return $reply->structured();
	}

	/** @param string $path file @return void plans and imports it */
	private function imported(string $path): void {
		$this->assertArrayHasKey('batch', $this->confirmed($path, $this->plan($path)));
	}

	/** @param int $table table @return array<int, array<int, mixed>> its rows by id, read through Tables */
	private function stored(int $table): array {
		$rows = [];
		foreach (WriteActor::run(self::OWNER, 'native', ['table_id' => $table])['rows'] as $row) {
			$rows[$row['id']] = array_column($row['data'], 'value', 'columnId');
		}
		ksort($rows);
		return $rows;
	}

	/** @param int $table table @param array<string, int> $columns its columns @return list<array<string, mixed>> its rows in order, by column title */
	private function byTitle(int $table, array $columns): array {
		return array_map(static fn (array $row): array => array_map(static fn (int $id): mixed => $row[$id] ?? null, $columns), array_values($this->stored($table)));
	}

	/** @param string $method HTTP method @param string $path path within the Tables app @param array<string, mixed> $body JSON body @return array<mixed> answer to the owner */
	private function api(string $method, string $path, array $body = []): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/tables' . $path, ['Authorization: ' . $this->login(self::OWNER)->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], "$method $path: {$response['body']}");
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
	}
}
