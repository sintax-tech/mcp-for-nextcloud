<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals};
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{FakeTablesWriteApp, ImportCalls, ImportRig, WriteScene};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** tables_import_file: only what was approved enters, once, and a receipt says no more than the table shows. */
final class ImportFileGuardsTest extends TestCase {
	use ImportCalls;

	private const FILE = '/Docs/events.csv';
	private const ARGUMENTS = ['table_id' => 1, 'path' => self::FILE];
	private const CSV = "Title,Amount\nGamma,25\nDelta,30\n";
	/** As long as the file, so only its bytes tell them apart. */
	private const OTHER = "Title,Amount\nWrong,66\nWrong,66\n";

	private FakeTablesWriteApp $app;

	/** @return void the write scene, on a version whose importer is known */
	protected function setUp(): void {
		$this->app = WriteScene::app('2.5.0');
	}

	/** @return void other bytes behind the same size, time and etag are another file */
	public function testOtherBytesWithTheSameMetadataPlanAgain(): void {
		$rig = $this->rig(self::CSV);
		$rig->etag = 'same';
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->files[self::FILE] = self::OTHER;
		$new = $this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan), 'alice'), 'the bytes changed');
		$this->assertSame([$plan['file']['etag'], $plan['file']['size']], [$new['file']['etag'], $new['file']['size']]);
		$this->assertSame(hash('sha256', self::OTHER), $new['file']['sha256']);
		$this->assertSame([[], []], [$rig->data->made, $this->app->callsOf('ImportService', 'importV2')]);
	}

	/** @return iterable<string, array{bool}> whether the file is exchanged before Tables starts or while it adds rows */
	public static function moments(): iterable {
		yield 'before Tables starts' => [true];
		yield 'while Tables adds rows' => [false];
	}

	/** @param bool $before moment of the exchange @return void a file exchanged after its last check never reaches Tables */
	#[DataProvider('moments')]
	public function testTablesOnlyGetsTheApprovedBytes(bool $before): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$given = null;
		$exchange = function () use ($rig, &$given): void {
			$rig->files[self::FILE] = self::OTHER;
			$given = array_column($rig->data->files, 'content');
		};
		$before ? $rig->beforeImport = $exchange : $this->app->beforeLine = $exchange;
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([self::CSV], $given);
		$this->assertSame(['total' => 2, 'applied' => 2, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame(hash('sha256', self::CSV), $receipt['file']['sha256']);
		$this->assertSame([[11 => 'Gamma', 12 => 25.0], [11 => 'Delta', 12 => 30.0]], $this->added());
		$this->assertSame([], $rig->data->files);
	}

	/** @return iterable<string, array{string, string, string}> file, its content and the cell of the formula */
	public static function formulas(): iterable {
		$sheet = static fn (array $cell): string => ImportRig::xlsx([['Title', 'Amount', 'Room'], ['Gamma', 1, 'A'], $cell]);
		yield 'without a stored result' => ['/a.xlsx', $sheet(['Delta', ['v' => '=1+2', 'formula' => true], 'B']), 'B3'];
		yield 'with a stored result' => ['/a.xlsx', $sheet(['Delta', ['v' => '=1+2', 'formula' => true, 'text' => '3'], 'B']), 'B3'];
		yield 'in a column nothing takes' => ['/a.xlsx', $sheet(['Delta', 2, ['v' => '=NOW()', 'formula' => true]]), 'C3'];
		yield 'in a CSV' => ['/a.csv', "Title,Amount\n=A9,2\n", 'A2'];
		yield 'as a title' => ['/a.csv', "=A9,Amount\nGamma,2\n", 'A1'];
	}

	/** @param string $path file @param string $content its bytes @param string $cell cell @return void a formula is neither calculated nor imported; the stub fails when one is */
	#[DataProvider('formulas')]
	public function testAFormulaIsRefused(string $path, string $content, string $cell): void {
		$rig = $this->rig($content, $path);
		$this->assertSame(ImportRefusals::formula($cell), $this->refusal(fn () => $rig->preview->preview(['path' => $path] + self::ARGUMENTS, 'alice')));
	}

	/** @return iterable<string, array{Closure(FakeTablesWriteApp): mixed}> what somebody else does at the last moment */
	public static function lateChanges(): iterable {
		yield 'column' => [static fn (FakeTablesWriteApp $app) => $app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'text', 'subtype' => 'line'])];
		yield 'row' => [static fn (FakeTablesWriteApp $app) => $app->withRow(1, 9, [11 => 'Somebody else'], createdBy: 'carol')];
		yield 'row in the place of another' => [static fn (FakeTablesWriteApp $app) => $app->withoutRow(1, 5)->withRow(1, 9, [11 => 'Somebody else'])];
		yield 'title' => [static fn (FakeTablesWriteApp $app) => $app->titles[1] = 'Renamed'];
		yield 'share' => [static fn (FakeTablesWriteApp $app) => $app->sharing('table', 1, 'group', 'staff', 'read')];
	}

	/** @param Closure(FakeTablesWriteApp): mixed $change change @return void the table and who has it are looked at right before the rows enter */
	#[DataProvider('lateChanges')]
	public function testALateChangeOfTheTablePlansAgain(Closure $change): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->beforeImport = fn () => $change($this->app);
		$new = $this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan), 'alice'), 'the table changed');
		$this->assertNotSame($plan['plan_state'], $new['plan_state']);
		$this->assertSame(ImportMessages::changed(), $new['warnings'][0]['message']);
		$this->assertSame([[], [], []], [$this->app->callsOf('ImportService', 'importV2'), $rig->data->files, $rig->held]);
	}

	/** @return void an approval is used up even when the table looks again as it did, with or without an answer */
	public function testAnApprovalIsUsedOnce(): void {
		foreach ([false, true] as $breaks) {
			$rig = $this->rig(self::CSV);
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$this->app->beforeLine = $breaks ? static fn (int $line) => $line === 3 ? throw new \RuntimeException('connection lost') : null : null;
			try {
				$rig->handler->handle(self::confirmed($plan), 'alice');
				$this->assertFalse($breaks);
			} catch (UncertainWriteFailure) {
				$this->assertTrue($breaks);
			}
			foreach (array_diff($this->app->rowIds(1), [5, 6]) as $id) {
				$this->app->withoutRow(1, $id);
			}
			$new = $this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan), 'alice'), 'the approval was used');
			$this->assertSame($plan['rows'], $new['rows'], 'nothing else differs');
			$this->assertSame([5, 6], $this->app->rowIds(1));
		}
	}

	/** @return void a row that broke after it was there is in the table, whatever Tables counts, and no line is called failed */
	public function testAnErrorAfterTheRowIsThereIsNoFailure(): void {
		$rig = $this->rig(self::CSV . "Echo,5000\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->sink = 'failAfter';
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([0, 4], [$receipt['rowsCounted'], $receipt['rowsInTable']]);
		$this->assertSame(['total' => 3, 'applied' => 2, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 0], $receipt['batch'], 'two rows were read back, the third line is not explained');
		$this->assertArrayNotHasKey('failed', $receipt);
		$this->assertContains(ImportMessages::linesUnknown(), $receipt['notes']);
		$this->assertContains(ImportMessages::totalDiffers(), $receipt['notes']);
		$this->assertStringEndsWith(ImportMessages::recovery(), $receipt['message']);
	}

	/** @return void a row with another value than the plan showed is not the approved one */
	public function testARowWithAnotherValueIsUncertain(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->afterCreate = function (): void {
			$this->app->withRow(1, 1002, [11 => 'Delta', 12 => 31.0]);
		};
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([1, 0, 1], [$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['uncertain']]);
		$this->assertContains(ImportMessages::linesUnknown(), $receipt['notes']);
	}

	/** @return void rows of somebody else are not taken for the ones of the file, and do not hide them */
	public function testRowsOfOthersAreNotCounted(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->beforeLine = fn (int $line) => $this->app->withRow(1, 1000 * $line, [11 => 'Gamma', 12 => 25.0], createdBy: 'carol');
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([2, 0], [$receipt['batch']['applied'], $receipt['batch']['uncertain']]);
		$this->assertContains(ImportMessages::totalDiffers(), $receipt['notes']);

		$this->app = WriteScene::app('2.5.0');
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->sink = 'refuse';
		$this->app->beforeLine = fn (int $line) => $this->app->withRow(1, 1000 * $line, [11 => 'Gamma', 12 => 25.0], createdBy: 'carol');
		$this->assertSame(['total' => 2, 'applied' => 0, 'failed' => 0, 'uncertain' => 2, 'not_attempted' => 0], self::json($rig->handler->handle(self::confirmed($plan), 'alice'))['batch']);
	}

	/** @return void rows that cannot be read back confirm nothing, whatever Tables counts */
	public function testRowsThatCannotBeReadBackAreUncertain(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->afterCreate = function (): void {
			$this->app->rowsFail = new \RuntimeException('rows unreadable');
		};
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['total' => 2, 'applied' => 0, 'failed' => 0, 'uncertain' => 2, 'not_attempted' => 0], $receipt['batch']);
		$this->assertContains(ImportMessages::notReadBack(), $receipt['notes']);
	}

	/** @return void counts other than the planned ones never name a line, and changed rows or new columns are told */
	public function testOtherCountsThanThePlanAreTold(): void {
		foreach ([['insertedRowsCount' => -1, 'errorsCount' => 1], ['insertedRowsCount' => -1], ['updatedRowsCount' => 1], ['createdColumnsCount' => 1]] as $miscount) {
			$this->app = WriteScene::app('2.5.0');
			$rig = $this->rig(self::CSV . "Echo,5000\n");
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$this->app->miscount = $miscount;
			$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
			$this->assertSame([2, 0, 1], [$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['uncertain']]);
			$this->assertArrayNotHasKey('failed', $receipt);
			$this->assertSame(!isset($miscount['insertedRowsCount']), in_array(ImportMessages::unexpected(), $receipt['notes'], true));
		}
	}

	/** @return void zeros a number or a text does not keep are a difference a person sees before agreeing */
	public function testZerosThatAreLostAreShown(): void {
		$rig = $this->rig("Title,Amount,Notes\nGamma,00123,1.50\nDelta,123,2.5\n");
		$this->assertSame(['Amount' => [['line' => 2, 'file' => '00123', 'stored' => '123']], 'Notes' => [['line' => 2, 'file' => '1.50', 'stored' => '1.5']]],
			array_column($rig->preview->preview(self::ARGUMENTS, 'alice')['differences'], 'examples', 'column'));

		$rig = $this->rig(ImportRig::xlsx([['Title', 'Amount'], [['v' => 7, 'text' => '007'], ['v' => 123, 'text' => '00123']]]), '/a.xlsx');
		$plan = $rig->preview->preview(['path' => '/a.xlsx'] + self::ARGUMENTS, 'alice');
		$this->assertSame(['Title' => [['line' => 2, 'file' => '007', 'stored' => '7']], 'Amount' => [['line' => 2, 'file' => '00123', 'stored' => '123']]],
			array_column($plan['differences'], 'examples', 'column'));
		$this->assertContains(ImportMessages::willDiffer(), array_column($plan['warnings'], 'message'));
	}

	/** @return void a line whose only value is a zero is a line, which Tables leaves out and may not even count */
	public function testALineWithOnlyAZeroIsLeftOutAndNamed(): void {
		$rig = $this->rig("Title,Amount\nGamma,1\n0,\n,0\n,\nDelta,2\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame(['inFile' => 4, 'toAdd' => 2, 'toSkip' => 2, 'withoutData' => 1, 'inTable' => 2], $plan['rows']);
		$this->assertSame([3 => ImportMessages::onlyZero(), 4 => ImportMessages::onlyZero()], array_column($plan['skipped'], 'reason', 'line'));
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['total' => 4, 'applied' => 2, 'failed' => 2, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([ImportMessages::line(3), ImportMessages::line(4)], array_column($receipt['failed'], 'label'));

		$many = $this->rig("Title\nGamma\n" . str_repeat("0\n", 200));
		$this->assertSame(ImportRefusals::tooManyRows(201), $this->refusal(fn () => $many->preview->preview(self::ARGUMENTS, 'alice')));
	}

	/** @return void a storage that keeps other bytes than it was given imports nothing */
	public function testACopyThatDiffersIsNotImported(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->data->keeps = self::OTHER;
		$this->assertSame(ImportMessages::notStarted(), $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
		$this->assertSame([[], [], [5, 6]], [$rig->data->files, $this->app->callsOf('ImportService', 'importV2'), $this->app->rowIds(1)]);
	}
}
