<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\BackgroundJob\ImportCopyJob;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * tables_import_file against the real Tables: what is left after the process ends in the middle, what is looked at right before
 * Tables starts and compared once it is done, and the lines and the memory that count.
 */
#[Group('tables')]
final class McpTablesImportLastLookTest extends ImportCellTestCase {
	/** @return void a process that ends itself removes its copy, and the hourly job removes the one of a process that was killed */
	public function testNoCopyStaysAfterTheProcessEnds(): void {
		if (!$this->offered()) {
			return;
		}
		$this->assertTrue(Server::get(IJobList::class)->has(ImportCopyJob::class, null), 'the server runs the job');
		$path = $this->put('ended.csv', SheetFile::csv([['Title'], ['First'], ['Second']]));
		$this->assertEnds('exit', $path);
		$this->assertSame([], $this->copies());

		[$this->table, $this->columns] = $this->newTable();
		$this->assertEnds('kill', $path);
		$left = $this->copies();
		$this->assertCount(1, $left);
		$this->runJob();
		$this->assertSame($left, $this->copies(), 'its import could still run');
		$folder = '/appdata_' . Server::get(IConfig::class)->getSystemValueString('instanceid') . '/tables/import/';
		Server::get(IRootFolder::class)->get($folder . $left[0])->touch(time() - 3_700);
		$this->runJob();
		$this->assertSame([], $this->copies());
	}

	/** @return void a file that is gone once its copy was made is not imported */
	public function testTheRightToReadTheFileIsCheckedLast(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('gone.csv', SheetFile::csv([['Title'], ['First']]));
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'atCopy' => ['path' => $path, 'delete' => true],
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'plan_state' => $this->plan($path)['plan_state']]]);
		$this->assertTrue($answer['atCopy'], 'the file was deleted: ' . $answer['text']);
		$this->assertTrue($answer['isError'], $answer['text']);
		$this->assertStringContainsString(CommonMessages::notFound(), $answer['text']);
		$this->assertSame([[], []], [$this->stored($this->table), $this->copies()]);
	}

	/** @return void a share that comes while Tables adds the rows is told, and no line is called applied */
	public function testAShareDuringTheImportLeavesTheResultUncertain(): void {
		if (!$this->offered()) {
			return;
		}
		$answer = $this->meanwhile(['POST', '/index.php/apps/tables/api/1/shares', ['nodeId' => $this->table, 'nodeType' => 'table', 'receiver' => WriteCellScene::READER,
			'receiverType' => 'user', 'permissionRead' => true]]);
		$this->assertSame(['total' => 2, 'applied' => 0, 'failed' => 0, 'uncertain' => 2, 'not_attempted' => 0], $answer['batch'], json_encode($answer));
		$this->assertSame([2, ImportMessages::audienceChanged()], [$answer['rowsCounted'], $answer['notes'][0]]);
		$this->assertSame(['First', 'Second'], array_column($this->stored($this->table), $this->columns['Title']));
	}

	/** @return void one more member of an application that already had the table is told as well, and one that comes before Tables starts is planned again */
	public function testANewMemberOfAnApplicationIsAnotherAudience(): void {
		if (!$this->offered()) {
			return;
		}
		$context = (int)$this->ocs('POST', '/contexts', ['name' => 'TB-49e members', 'iconName' => 'star', 'description' => '', 'nodes' => [['id' => $this->table, 'type' => 0, 'permissions' => 1, 'order' => 0]]])['id'];
		$this->later(fn () => $this->ocs('DELETE', "/contexts/$context"));
		$member = static fn (string $user): array => ['POST', '/index.php/apps/tables/api/1/shares', ['nodeId' => $context, 'nodeType' => 'context', 'receiver' => $user, 'receiverType' => 'user']];
		$path = $this->put('members.csv', SheetFile::csv([['Title'], ['First'], ['Second']]));
		$plan = $this->interrupted($path, $this->plan($path), ['requests' => [$member(WriteCellScene::READER)]]);
		$this->assertTrue($plan['requiresConfirmation'] ?? false, json_encode($plan));
		$this->assertSame([], $this->stored($this->table));

		$answer = $this->meanwhile($member(WriteCellScene::VIEWER));
		$this->assertSame([0, 2, 2], [$answer['batch']['applied'], $answer['batch']['uncertain'], $answer['rowsCounted']], json_encode($answer));
		$this->assertSame(ImportMessages::audienceChanged(), $answer['notes'][0]);
	}

	/** @return void a row another app adds in the same process, while Tables tells it about the first one, leaves no line called applied */
	public function testARowOfAnotherAppInTheSameProcessIsNotCounted(): void {
		if (!$this->offered()) {
			return;
		}
		$path = $this->put('listener.csv', SheetFile::csv([['Title'], ['First'], ['Second']]));
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL,
			'during' => ['row' => 1, 'authorization' => '', 'requests' => [], 'adds' => ['table' => $this->table, 'data' => [['columnId' => $this->columns['Title'], 'value' => 'Second']]]],
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'plan_state' => $this->plan($path)['plan_state']]])['structured'];
		$this->assertSame(['total' => 2, 'applied' => 0, 'failed' => 0, 'uncertain' => 2, 'not_attempted' => 0], $answer['batch'], json_encode($answer));
		$this->assertSame([2, 3], [$answer['rowsCounted'], $answer['rowsInTable']]);
		$this->assertContains(ImportMessages::linesUnknown(), $answer['notes']);
	}

	/** @return void an equal row the same person adds meanwhile is told apart from the rows of the import */
	public function testAnEqualRowOfTheSamePersonIsNotCounted(): void {
		if (!$this->offered()) {
			return;
		}
		$answer = $this->meanwhile(['POST', "/index.php/apps/tables/api/1/tables/$this->table/rows", ['data' => [$this->columns['Title'] => 'Second', $this->columns['Amount'] => 2]]]);
		$this->assertSame([2, 0, 2, 3], [$answer['batch']['applied'], $answer['batch']['uncertain'], $answer['rowsCounted'], $answer['rowsInTable']], json_encode($answer));
		$this->assertContains(ImportMessages::totalDiffers(), $answer['notes']);
	}

	/** @return void a line with a value in an ignored column counts toward the limit and is told, also when Tables is done */
	public function testLinesOfIgnoredColumnsCount(): void {
		if (!$this->offered()) {
			return;
		}
		$rows = static fn (int $lines): string => SheetFile::csv([['Title', 'Unknown'], ['First', 'a'], ...array_fill(0, $lines, [null, 'b'])]);
		$reply = $this->call($this->put('many.csv', $rows(200)));
		$this->assertStringContainsString(ImportRefusals::tooManyRows(201), $reply->text());
		$path = $this->put('some.csv', $rows(2));
		$plan = $this->plan($path);
		$this->assertSame([3, 1, 2], [$plan['rows']['inFile'], $plan['rows']['toAdd'], $plan['rows']['toSkip']]);
		$this->assertContains(ImportMessages::linesOutside(2), $plan['notes']);
		$this->assertSame(['total' => 3, 'applied' => 1, 'failed' => 2, 'uncertain' => 0, 'not_attempted' => 0], $this->confirmed($path, $plan)['batch']);
	}

	/** @return void with a low memory limit a big sheet is refused in time, and one of the usual size is read */
	public function testALowMemoryLimitIsKept(): void {
		if (!$this->offered()) {
			return;
		}
		$rows = static fn (int $lines): string => SheetFile::xlsx(array_map(static fn (int $line): array => array_map(static fn (int $column): string => "cell $line $column", range(1, 20)), range(1, $lines)));
		foreach ([[201, null], [2_300, ImportRefusals::memory()]] as [$lines, $refusal]) {
			$read = WriteActor::run(self::OWNER, 'read-sheet', ['name' => 'a.xlsx', 'content' => base64_encode($rows($lines))], '128M');
			$this->assertSame($refusal, $read['refused'], $lines . ' lines');
			$this->observe("memory of 128 MB, $lines lines: " . intdiv($read['peak'], 1024 * 1024) . ' MB');
		}
	}

	/** @return void a file the process has no memory for gets an answer, not even its kind being looked at, and the library reads the ones that pass */
	public function testNoFileEndsTheProcess(): void {
		if (!$this->offered()) {
			return;
		}
		$utf16 = static fn (string $text): string => "\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
		foreach (['UTF-16 rows' => $utf16("Title,Amount\n" . str_repeat(str_repeat('b', 4_700) . ",1\n", 199)), 'one line' => "Title\n" . str_repeat('b', 2_000_000)] as $case => $content) {
			foreach ([3 => ImportRefusals::memory(), 66 => ImportRefusals::memory(), 320 => null] as $megabytes => $refusal) {
				$read = WriteActor::run(self::OWNER, 'read-sheet', ['name' => 'a.csv', 'content' => base64_encode($content), 'room' => $megabytes * 1024 * 1024]);
				$this->assertSame($refusal, $read['refused'], "$case with $megabytes MB");
			}
		}
		$started = microtime(true);
		$read = WriteActor::run(self::OWNER, 'read-sheet', ['name' => 'a.csv', 'content' => base64_encode($utf16("A\n\"" . str_repeat("b\n", 340_000)))]);
		$this->assertSame(ImportRefusals::unreadable(), $read['refused'], 'an open quote in UTF-16');
		$this->assertLessThan(5.0, microtime(true) - $started, 'the library was not asked');
	}

	/** @return void a formula in a sheet that would not be imported is refused */
	public function testAFormulaInAnotherSheetIsRefused(): void {
		if (!$this->offered()) {
			return;
		}
		$other = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><f>1+1</f></c></row></sheetData></worksheet>';
		$reply = $this->call($this->put('two.xlsx', SheetFile::xlsx([['Title'], ['First']], [], [], ['xl/worksheets/sheet2.xml' => $other])));
		$this->assertTrue($reply->isError(), $reply->describe());
		$this->assertStringContainsString(ImportRefusals::formulaElsewhere(), $reply->text());
	}

	/** @param string $how exit or kill @param string $path file @return void its import ends there, right after the first row */
	private function assertEnds(string $how, string $path): void {
		$arguments = ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'plan_state' => $this->plan($path)['plan_state']];
		try {
			WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'arguments' => $arguments, 'during' => ['row' => 1, 'authorization' => '', 'requests' => [], 'end' => $how]]);
		} catch (\RuntimeException) {
			$this->assertSame(['First'], array_column($this->stored($this->table), $this->columns['Title']), $how);
			return;
		}
		$this->fail('the process did not end: ' . $how);
	}

	/** @param array{string, string, array<string, mixed>} $request what somebody sends once the first row is stored @return array<string, mixed> receipt of an import of two rows */
	private function meanwhile(array $request): array {
		$path = $this->put('meanwhile.csv', SheetFile::csv([['Title', 'Amount'], ['First', 1], ['Second', 2]]));
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'during' => ['row' => 1, 'authorization' => $this->login(self::OWNER)->authorization(), 'requests' => [$request]],
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $this->plan($path)['plan_state']]]);
		$this->assertFalse($answer['isError'], $answer['text']);
		return $answer['structured'];
	}

	/** @return void runs the job as the server does */
	private function runJob(): void {
		$job = Server::get(ImportCopyJob::class);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}
}
