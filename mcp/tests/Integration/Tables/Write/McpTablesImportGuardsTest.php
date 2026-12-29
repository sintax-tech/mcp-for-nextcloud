<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Modules\Tables\Integration\SheetArchive;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals};
use OCA\Mcp\Tests\Integration\Support\Http;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Server;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * What tables_import_file must not let through, against the real Tables, its spreadsheet library and Files: other bytes than the
 * approved ones, formulas, sheets that fill the memory, a table that changed at the last moment and a second use of an approval.
 */
#[Group('tables')]
final class McpTablesImportGuardsTest extends ImportCellTestCase {
	private const MEGABYTE = 1024 * 1024;

	/** @return void a file exchanged after the last check, or while Tables adds the rows, does not reach the table */
	public function testOnlyTheApprovedBytesEnter(): void {
		if (!$this->offered()) {
			return;
		}
		$approved = SheetFile::csv([['Title', 'Amount'], ['First', 1], ['Second', 2]]);
		$other = SheetFile::csv([['Title', 'Amount'], ['Wrong', 8], ['Wronger', 9]]);
		$path = $this->put('exchanged.csv', $approved);
		$answer = $this->interrupted($path, $this->plan($path), ['path' => $path, 'content' => $other]);
		$this->assertSame($other, $this->node(self::OWNER, $path)->getContent(), 'the file was exchanged');
		$this->assertSame([2, 0], [$answer['batch']['applied'], $answer['batch']['uncertain']], json_encode($answer));
		$this->assertSame(hash('sha256', $approved), $answer['file']['sha256']);
		$this->assertSame(['First', 'Second'], array_column($this->stored($this->table), $this->columns['Title']));
		$this->assertSame([], $this->copies());

		$plan = $this->plan($path);
		$this->assertSame('Wrong', $plan['sample'][0]['cells'][0]['value'], 'the next plan shows the file as it is now');
	}

	/** @return void a formula is refused with its cell, with a stored result or without one, and in a CSV */
	public function testAFormulaIsRefused(): void {
		if (!$this->offered()) {
			return;
		}
		$titles = ['Title', 'Amount'];
		foreach ([
			'no-result.xlsx' => SheetFile::xlsx([$titles, ['First', 1], ['Second', ['1+2']]]),
			'result.xlsx' => SheetFile::xlsx([$titles, ['First', 1], ['Second', ['1+2', '3']]]),
			'formula.csv' => SheetFile::csv([$titles, ['First', 1], ['Second', '=1+2']]),
		] as $name => $content) {
			$reply = $this->call($this->put($name, $content));
			$this->assertTrue($reply->isError(), $name . $reply->describe());
			$this->assertStringContainsString(ImportRefusals::formula('B3'), $reply->text(), $name);
		}
		$this->assertSame([], $this->stored($this->table));
	}

	/** @return void with the library of Tables, a few bytes cannot fill the memory, and a sheet at the limits fits in it */
	public function testTheMemoryOfASheetIsBounded(): void {
		if (!$this->offered()) {
			return;
		}
		$rows = static fn (int $lines, int $columns): array => array_map(static fn (int $line): array => array_map(static fn (int $column): string => "cell $line $column", range(1, $columns)), range(1, $lines));
		$cells = ImportRefusals::tooManyCells();
		$formatted = '<cols><col min="1" max="16384" width="9" customWidth="1"/></cols>';
		foreach ([
			'formatted columns' => [SheetFile::xlsx($rows(200, 2), [], [$formatted]), $cells],
			'a link over the sheet' => [SheetFile::xlsx($rows(3, 2), [], ['', '<hyperlinks><hyperlink ref="A1:XFD1048576" location="A1"/></hyperlinks>']), $cells],
			'a last line far away' => [SheetFile::xlsx($rows(3, 2), [], ['', ''], ['xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>1</v></c></row><row r="1048576"><c r="A1048576"><v>1</v></c></row></sheetData></worksheet>']), $cells],
			'formats' => [SheetFile::xlsx($rows(3, 2), [], [], ['xl/styles.xml' => SheetFile::styles(130_000)]), $cells],
			'many bytes in a few' => [SheetFile::xlsx($rows(3, 2), [], [], ['xl/media/blank.bin' => str_repeat(' ', SheetArchive::MAX_EXPANDED + 1)]), ImportRefusals::tooLarge()],
			'an external entity' => [SheetFile::xlsx($rows(3, 2), [], [], ['xl/sharedStrings.xml' => '<!DOCTYPE d [<!ENTITY a SYSTEM "file:///etc/passwd">]><d>&a;</d>']), ImportRefusals::unreadable()],
			'cells at the limit' => [SheetFile::xlsx($rows(2300, 20)), null],
			'formats at the limit' => [SheetFile::xlsx($rows(3, 2), [], [], ['xl/styles.xml' => SheetFile::styles(12_400)]), null],
		] as $case => [$content, $refusal]) {
			$this->assertLessThan(2 * self::MEGABYTE, strlen($content), $case);
			$read = WriteActor::run(self::OWNER, 'read-sheet', ['name' => 'a.xlsx', 'content' => base64_encode($content)]);
			$this->observe('memory, ' . $case . ': ' . intdiv($read['peak'], self::MEGABYTE) . ' MB');
			$this->assertSame($refusal, $read['refused'], $case);
			$this->assertLessThan(200 * self::MEGABYTE, $read['peak'], $case);
		}
	}

	/** @return void a row, a column or a share that came after the checks of the plan stops the import before Tables starts */
	public function testALateChangeOfTheTablePlansAgain(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('late.csv', SheetFile::csv([['Title', 'Amount'], ['Mine', 1]]));
		$tables = '/index.php/apps/tables/api/1';
		foreach ([
			'share' => ['POST', "$tables/shares", ['nodeId' => $this->table, 'nodeType' => 'table', 'receiver' => WriteCellScene::READER, 'receiverType' => 'user', 'permissionRead' => true]],
			'column' => ['PUT', "$tables/columns/{$this->columns['Amount']}", ['title' => 'Total']],
			'row' => ['POST', "$tables/tables/$this->table/rows", ['data' => [$this->columns['Title'] => 'Theirs']]],
		] as $what => $request) {
			$plan = $this->plan($path);
			$answer = $this->interrupted($path, $plan, ['requests' => [$request]]);
			$this->assertTrue($answer['requiresConfirmation'] ?? false, $what . json_encode($answer));
			$this->assertNotSame($plan['plan_state'], $answer['plan_state'], $what);
			$this->assertNotContains('Mine', array_column($this->stored($this->table), $this->columns['Title']), $what);
		}
		$this->assertSame([], $this->copies());
	}

	/** @return void an approval is used up although its rows were deleted again, as after a receipt that got lost */
	public function testAnApprovalIsUsedOnceEvenWhenTheRowsAreGone(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('once.csv', SheetFile::csv([['Title'], ['Once']]));
		$plan = $this->plan($path);
		$this->assertSame(1, $this->confirmed($path, $plan)['batch']['applied']);
		$this->api('DELETE', '/api/1/rows/' . array_key_first($this->stored($this->table)));
		$again = $this->confirmed($path, $plan);
		$this->assertTrue($again['requiresConfirmation'] ?? false, json_encode($again));
		$this->assertSame($plan['rows'], $again['rows']);
		$this->assertSame([], $this->stored($this->table));
	}

	/** @return void two confirmations of one plan at the same time add the rows once */
	public function testTwoConfirmationsAtOnceAddTheRowsOnce(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('twice.csv', SheetFile::csv([['Title'], ['One'], ['Two']]));
		$arguments = ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'plan_state' => $this->plan($path)['plan_state']];
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'arguments' => $arguments, 'during' => ['row' => 1, 'authorization' => $this->login(self::OWNER)->authorization(),
			'requests' => [['POST', '/index.php/apps/mcp/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => self::TOOL, 'arguments' => $arguments]]]]]]);
		$this->assertSame(2, $answer['structured']['batch']['applied'], $answer['text']);
		$this->assertSame(['One', 'Two'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void rows whose listener failed after they were stored are in the table: Tables counts errors, the receipt names no failure */
	public function testAnErrorAfterTheRowIsThereIsNoFailure(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('listener.csv', SheetFile::csv([['Title', 'Amount'], ['First', 1], ['Too much', 5000], ['Third', 3]]));
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'failAfterInsert' => true,
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'plan_state' => $this->plan($path)['plan_state']]])['structured'];
		$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 0], $answer['batch'], json_encode($answer));
		$this->assertArrayNotHasKey('failed', $answer);
		$this->assertContains(ImportMessages::linesUnknown(), $answer['notes']);
		$this->assertSame(['First', 'Third'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void a table of which only a view or an application is shared asks for the second agreement */
	public function testAViewOrAnApplicationOfTheTableAsksAgain(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('audience.csv', SheetFile::csv([['Title'], ['Seen by others']]));
		$this->assertArrayNotHasKey('shared', $this->plan($path), 'nobody else has it yet');
		$view = (int)$this->api('POST', "/api/1/tables/$this->table/views", ['title' => 'TB-49e view', 'emoji' => null])['id'];
		$share = $this->api('POST', '/api/1/shares', ['nodeId' => $view, 'nodeType' => 'view', 'receiver' => WriteCellScene::READER, 'receiverType' => 'user', 'permissionRead' => true]);
		$plan = $this->plan($path);
		$this->assertTrue($plan['shared'] ?? false, json_encode($plan));
		$this->confirmed($path, $plan);
		$this->assertSame([], $this->stored($this->table));
		$this->api('DELETE', '/api/1/shares/' . $share['id']);
		$this->assertArrayNotHasKey('shared', $this->plan($path));

		$context = (int)$this->ocs('POST', '/contexts', ['name' => 'TB-49e application', 'iconName' => 'star', 'description' => '', 'nodes' => [['id' => $this->table, 'type' => 0, 'permissions' => 1, 'order' => 0]]])['id'];
		$this->later(fn () => $this->ocs('DELETE', "/contexts/$context"));
		$this->api('POST', '/api/1/shares', ['nodeId' => $context, 'nodeType' => 'context', 'receiver' => WriteCellScene::READER, 'receiverType' => 'user']);
		$plan = $this->plan($path);
		$this->assertTrue($plan['shared'] ?? false, json_encode($plan));
		$this->confirmed($path, $plan);
		$this->assertSame([], $this->stored($this->table));
		$this->assertSame(1, $this->confirmed($path, $plan, ['confirm_shared' => true])['batch']['applied']);
	}

	/** @return void a download taken back and a folder outside the scope count between the plan and its confirmation; no address or version is a path */
	public function testTheReachOfAFileIsCheckedAgain(): void {
		if (!$this->offered()) {
			return;
		}
		$shared = $this->ensureFolder(self::ALICE, $this->run)->newFile("revoked-$this->run.csv", SheetFile::csv([['Title'], ['View only']]));
		$share = Server::get(IManager::class)->getShareById($this->shareToUser($shared, self::ALICE, self::OWNER)->getFullId());
		$path = '/' . $shared->getName();
		$plan = $this->plan($path);
		$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', false));
		Server::get(IManager::class)->updateShare($share);
		$this->assertRefused($path, ['confirm' => true, 'plan_state' => $plan['plan_state']]);

		$path = $this->put('scoped.csv', SheetFile::csv([['Title'], ['Out of scope']]));
		$plan = $this->plan($path);
		$scope = static fn (?array $folders) => Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', self::OWNER, 'files', $folders);
		$scope([]);
		try {
			$this->assertRefused($path);
			$this->assertRefused($path, ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		} finally {
			$scope(null);
		}
		foreach (['https://example.org/a.csv', 'file:///etc/passwd.csv', "/../files_versions/$this->run/scoped.csv", "/$this->run/../../files/$this->run/scoped.csv", '/files_versions/a.csv.v1700000000'] as $address) {
			$this->assertRefused($address);
		}
		$this->assertSame([], $this->stored($this->table));
	}

	/** @param string $path file @param array<string, mixed> $more further arguments @return void the call is refused */
	private function assertRefused(string $path, array $more = []): void {
		$reply = $this->call($path, $more);
		$this->assertSame(200, $reply->status, $path . ' ' . $reply->describe());
		$this->assertFalse($reply->ok(), $path . ' ' . $reply->describe());
	}

	/** @param string $path file @param array<string, mixed> $plan its plan @param array<string, mixed> $change what happens once the import made its copy @return array<string, mixed> answer to the confirmed call */
	private function interrupted(string $path, array $plan, array $change): array {
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'atCopy' => $change + ['authorization' => $this->login(self::OWNER)->authorization()],
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']]]);
		$this->assertTrue($answer['atCopy'], 'the change came: ' . $answer['text']);
		$this->assertFalse($answer['isError'], $answer['text']);
		return $answer['structured'];
	}

	/** @return list<string> copies of this app left in the app data of Tables */
	private function copies(): array {
		try {
			$files = Server::get(IAppDataFactory::class)->get('tables')->getFolder('import')->getDirectoryListing();
		} catch (NotFoundException) {
			return [];
		}
		return array_values(array_filter(array_map(static fn (object $file): string => $file->getName(), $files), static fn (string $name): bool => str_starts_with($name, 'mcp_')));
	}

	/** @param string $method HTTP method @param string $path path within the second API of Tables @param array<string, mixed> $body JSON body @return array<string|int, mixed> its data */
	private function ocs(string $method, string $path, array $body = []): array {
		$response = Http::request($method, Http::BASE . '/ocs/v2.php/apps/tables/api/2' . $path, ['Authorization: ' . $this->login(self::OWNER)->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], "$method $path: {$response['body']}");
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['ocs']['data'];
	}
}
