<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCP\Server;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * tables_import_file against the real Tables and Files apps, over the production endpoint. The rows are read back through
 * Tables, and a second table filled by the request of the Tables screen says what its own import makes of the same file.
 */
#[Group('tables')]
final class McpTablesImportFileTest extends ImportCellTestCase {
	private const TITLES = ['Title', 'Amount', 'Day', 'Status', 'Remarks'];
	/** Serial number of 2026-01-01 in a spreadsheet. */
	private const NEW_YEAR = 46023;

	/** @return void the tool is there only for the releases whose importer was read, and the access inspector says why it is not */
	public function testOnlyAKnownImporterIsOffered(): void {
		$reason = Server::get(TablesWriteCapabilities::class)->capabilityReason() ?? [];
		$closed = array_merge($reason['operations'] ?? [], ...array_column($reason['also'] ?? [], 'operations'));
		$this->assertSame($this->offered(), !in_array('import_file', $closed, true));
	}

	/** @return void fifty rows of a CSV: the plan writes nothing, the counts match and every value is the one of the file */
	public function testFiftyRowsOfACsvEnter(): void {
		if (!$this->offered()) {
			return;
		}
		$rows = [];
		for ($number = 1; $number <= 50; $number++) {
			$rows[] = ["Row $number", $number + 0.5, self::day($number), $number % 2 ? 'Open' : 'Done', 'left out'];
		}
		$this->assertFiftyEnter('fifty.csv', SheetFile::csv([self::TITLES, ...$rows]));
	}

	/** @return void the same fifty rows from an XLSX, whose days are numbers shown as dates */
	public function testFiftyRowsOfAnXlsxEnter(): void {
		if (!$this->offered()) {
			return;
		}
		$rows = [];
		for ($number = 1; $number <= 50; $number++) {
			$rows[] = ["Row $number", $number + 0.5, self::NEW_YEAR + $number, $number % 2 ? 'Open' : 'Done', 'left out'];
		}
		$this->assertFiftyEnter('fifty.xlsx', SheetFile::xlsx([self::TITLES, ...$rows], [2]));
	}

	/** @return void a column of row ids is refused before writing, and the row it names stays as it was */
	public function testAColumnOfRowIdsIsRefused(): void {
		if (!$this->offered()) {
			return;
		}
		$this->imported($this->put('first.csv', SheetFile::csv([['Title'], ['Original']])));
		$before = $this->stored($this->table);
		$reply = $this->call($this->put('ids.csv', SheetFile::csv([['ID', 'Title'], [array_key_first($before), 'Replaced']])));
		$this->assertTrue($reply->isError(), $reply->describe());
		$this->assertSame($before, $this->stored($this->table));
	}

	/** @return void a line Tables does not take is named in the plan and in the receipt, and the others enter */
	public function testAnInvalidLineIsReportedAndTheOthersEnter(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('one-bad.csv', SheetFile::csv([['Title', 'Amount'], ['First', 1], ['Too much', 5000], ['Third', 3]]));
		$plan = $this->plan($path);
		$this->assertSame(['inFile' => 3, 'toAdd' => 2, 'toSkip' => 1, 'withoutData' => 0, 'inTable' => 0], $plan['rows']);
		$this->assertSame([3], array_column($plan['skipped'], 'line'));
		$receipt = $this->confirmed($path, $plan);
		$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 1, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], json_encode($receipt));
		$this->assertSame([1], array_column($receipt['failed'], 'index'));
		$this->assertSame(['First', 'Third'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void dates, numbers with a comma or leading zeros and selections are stored as the import of the Tables screen stores them, and the plan showed those values */
	public function testValuesEnterAsInTheImportOfTheScreen(): void {
		if (!$this->offered()) {
			return;
		}
		$titles = array_slice(self::TITLES, 0, 4);
		$path = $this->put('values.csv', SheetFile::csv([$titles,
			['Comma', '12,5', '2026-12-31', 'Open'], ['Thousands', '1.234,5', '31.12.2026', 'done'], ['Month first', '7', '12/31/2026', 'Unknown'],
			['Day first', '8', '31/12/2026', 'Done'], ['Decimals', '7.129', '', ''], ['Words', 'ten', 'tomorrow-ish', ''], ['00123', '00123', '', 'Open'], ['', '9', '2026-01-02', 'Open'], ['0', '', '', ''],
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
		$this->assertSame([count($expected), 9 - count($expected), 0], [$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['uncertain']], json_encode($receipt));
		$changed = array_column(array_filter($plan['differences'], static fn (array $found): bool => $found['kind'] === 'changed'), 'examples', 'column');
		$this->assertSame(['12', '1.23', '7.13'], array_column($changed['Amount'], 'stored'));
		$this->assertSame(['Amount' => 4], array_intersect_key(array_column(array_filter($plan['differences'], static fn (array $found): bool => $found['kind'] === 'changed'), 'count', 'column'), ['Amount' => 0]), 'also 00123');
		$this->assertSame(['00123', 123], [$expected[6]['Title'], $expected[6]['Amount']]);
		$this->assertSame([9, 10], array_column($plan['skipped'], 'line'), 'a line with only a zero is one Tables leaves out without a word');
		$this->assertSame([12, 1.23, 7.13], [$expected[0]['Amount'], $expected[1]['Amount'], $expected[4]['Amount']]);
	}

	/** @return void a file excluded from MCP is as good as missing, before the plan and after it; so is one shared without download */
	public function testAFileOutOfReachIsRefused(): void {
		if (!$this->offered()) {
			return;
		}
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
		if (!$this->offered()) {
			return;
		}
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
		if (!$this->offered()) {
			return;
		}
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
		if (!$this->offered()) {
			return;
		}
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
}
