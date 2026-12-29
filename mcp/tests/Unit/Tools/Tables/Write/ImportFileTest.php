<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Mcp\Batch\BatchMessages;
use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicy, PlanCard, PlanRenderer};
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, ImportMessages, ImportRefusals, RowBatchMessages, RowWriteMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Tools\ImportFile;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{FakeTablesWriteApp, ImportCalls, ImportRig, TablesHandlers, TablesScene, WriteScene};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** tables_import_file: what the plan says Tables will do, that it then does just that once, and what is said when it does not. */
final class ImportFileTest extends TestCase {
	use ImportCalls;

	private const FILE = '/Docs/events.csv';
	private const ARGUMENTS = ['table_id' => 1, 'path' => self::FILE];
	private const CSV = "Title,Amount,Due,Room\nGamma,25,2026-12-01,A\nDelta,30,2026-12-02,B\n";

	private FakeTablesWriteApp $app;

	/** @return void the write scene, on a version whose importer is known */
	protected function setUp(): void {
		$this->app = WriteScene::app('2.5.0');
	}

	/** @return void the tool needs both grants and its capability, and never skips its confirmation */
	public function testTheToolNeedsTheImportGrantAndReadingFiles(): void {
		$definition = ImportFile::definition();
		$this->assertSame(['tables', 'import_file', ['import_file'], ['files' => 'read'], ['tables.native_import_api'], 'tables'],
			[$definition->module, $definition->operation, $definition->grantAllOf, $definition->moduleGrantsAnyOf, $definition->requires, $definition->app]);
		$this->assertStringNotContainsString($definition->name, (string)json_encode(ConfirmationPolicy::OPERATIONS));
	}

	/** @return void the plan shows columns, counts and values, and one confirmed call adds those rows */
	public function testAFileIsPlannedAndThenImportedOnce(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame([5, 6], $this->app->rowIds(1), 'the plan writes nothing');
		$this->assertSame([], $this->app->callsOf('ImportService', 'importV2'));
		$this->assertSame(['tableId' => 1, 'url' => TablesScene::BASE . '#/table/1', 'title' => 'Table 1'], $plan['target']);
		$this->assertSame(['path' => self::FILE, 'size' => strlen(self::CSV), 'etag' => md5(self::CSV), 'sha256' => hash('sha256', self::CSV)], $plan['file']);
		$this->assertSame(['inFile' => 2, 'toAdd' => 2, 'toSkip' => 0, 'withoutData' => 0, 'inTable' => 2], $plan['rows']);
		$this->assertSame(['A' => 'Title', 'B' => 'Amount', 'C' => 'Due'], array_column($plan['columns'], 'column', 'letter'));
		$this->assertSame([['letter' => 'D', 'title' => 'Room', 'reason' => ImportMessages::unknownColumn()]], $plan['ignored']);
		$this->assertContains('Status', $plan['notFilled']);
		$this->assertSame(['line' => 2, 'cells' => [['columnId' => 11, 'value' => 'Gamma', 'column' => 'Title'], ['columnId' => 12, 'value' => '25', 'column' => 'Amount'],
			['columnId' => 18, 'value' => '2026-12-01', 'column' => 'Due']]], $plan['sample'][0]);
		$this->assertSame([[], [], false, false], [$plan['skipped'], $plan['differences'], isset($plan['warnings']), isset($plan['shared'])]);
		$this->assertContains(ImportMessages::noUndo(), $plan['notes']);

		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['total' => 2, 'applied' => 2, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([2, 4, false, [ImportMessages::noUndo()]], [$receipt['rowsCounted'], $receipt['rowsInTable'], $receipt['recoverable'], $receipt['notes']]);
		$this->assertArrayNotHasKey('failed', $receipt);
		$this->assertSame([[11 => 'Gamma', 12 => 25.0, 18 => '2026-12-01'], [11 => 'Delta', 12 => 30.0, 18 => '2026-12-02']], $this->added());
		$this->assertCount(1, $rig->data->made);
		$this->assertMatchesRegularExpression('/^mcp_1_[0-9a-f]{32}\.csv$/', $rig->data->made[0]);
		$this->assertSame([], $rig->data->files, 'the copy for Tables is gone');
		$this->assertSame([['alice', 'app_file', $rig->data->made[0], 1, null, false, [
			['action' => 'exist', 'existColumn' => ['id' => 11, 'label' => 'Title']], ['action' => 'exist', 'existColumn' => ['id' => 12, 'label' => 'Amount']],
			['action' => 'exist', 'existColumn' => ['id' => 18, 'label' => 'Due']], ['action' => 'ignore']]]], $this->app->callsOf('ImportService', 'importV2'));
		$this->assertSame([['alice', 'tables', 'import_file', ['1']]], $rig->asked);
		$this->assertSame([], $rig->held);

		$this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan), 'alice'), 'repeating the approved call plans again instead of adding the rows twice');
	}

	/** @return void a dated XLSX cell, a percentage, labels, a box and a relation enter as Tables reads them, and the plan shows it */
	public function testTheKindsOfColumnsEnterAsTablesReadsThem(): void {
		$this->app->withColumn(['id' => 24, 'tableId' => 1, 'title' => 'Share', 'type' => 'number', 'subtype' => '', 'numberSuffix' => '%'])->grant('alice', 'table', 2, 'read');
		$rig = $this->rig(ImportRig::xlsx([
			['Title', 'Due', 'Share', 'Status', 'Tags', 'Done', 'Ref', 'Notes'],
			['Gamma', ['v' => 46000, 'date' => true, 'text' => '09/12/2025'], ['v' => 0.25, 'text' => '25%'], 'Closed', 'Blue, red', true, 'Hall', 'A = B'],
		]), $path = '/Docs/events.xlsx');
		$plan = $rig->preview->preview(['path' => $path] + self::ARGUMENTS, 'alice');
		$this->assertSame('Sheet 1', $plan['file']['sheet']);
		$this->assertSame(['Gamma', '2025-12-09', '25 %', 'Closed', 'Blue, red', ImportMessages::yes(), 'Hall', 'A = B'], array_column($plan['sample'][0]['cells'], 'value'));
		$this->assertSame([], $plan['differences']);
		$this->assertArrayNotHasKey('warnings', $plan);
		$receipt = self::json($rig->handler->handle(self::confirmed($plan, $path), 'alice'));
		$this->assertSame(1, $receipt['batch']['applied']);
		$this->assertSame([[11 => 'Gamma', 18 => '2025-12-09', 24 => 25.0, 13 => 2, 15 => [1, 10], 16 => 'true', 21 => 7, 22 => 'A = B']], $this->added());
	}

	/** @return void a number is shown with the decimals every reading of the column gives, and counts as changed when that drops some */
	public function testNumbersAreShownWithTheDecimalsOfTheColumn(): void {
		$this->app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberDecimals' => 2])
			->withColumn(['id' => 24, 'tableId' => 1, 'title' => 'Whole', 'type' => 'number', 'subtype' => '']);
		$rig = $this->rig("Title,Amount,Whole\nA,7.129,7.9\nB,7.12,7\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertEquals([['7.13', '7'], ['7.12', '7']], array_map(static fn (array $row): array => array_slice(array_column($row['cells'], 'value'), 1), $plan['sample']));
		$this->assertSame(['Amount' => [['line' => 2, 'file' => '7.129', 'stored' => '7.13']], 'Whole' => [['line' => 2, 'file' => '7.9', 'stored' => '7']]],
			array_column($plan['differences'], 'examples', 'column'));
	}

	/** @return void rows Tables refuses are named before and after, the others enter, and values it changes or drops are shown */
	public function testRowsAndValuesTablesDoesNotTakeAreToldBeforeAndAfter(): void {
		$rig = $this->rig("Title,Amount,Status\nGamma,\"1,5\",Open\n,3,Open\nBig,5000,Open\nDelta,abc,Lost\n,,\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame(['inFile' => 4, 'toAdd' => 2, 'toSkip' => 2, 'withoutData' => 1, 'inTable' => 2], $plan['rows']);
		$this->assertSame([['line' => 3, 'reason' => 'Title: ' . RowWriteMessages::mandatoryMissing()], ['line' => 4, 'reason' => 'Amount: ' . ImportMessages::outOfRange()]], $plan['skipped']);
		$this->assertSame([
			['columnId' => 12, 'column' => 'Amount', 'kind' => 'changed', 'count' => 1, 'examples' => [['line' => 2, 'file' => '1,5', 'stored' => '1']]],
			['columnId' => 12, 'column' => 'Amount', 'kind' => 'emptied', 'count' => 1, 'examples' => [['line' => 5, 'file' => 'abc']]],
			['columnId' => 13, 'column' => 'Status', 'kind' => 'emptied', 'count' => 1, 'examples' => [['line' => 5, 'file' => 'Lost']]],
		], $plan['differences']);
		$this->assertSame([ImportMessages::willSkip(2), ImportMessages::willDiffer()], array_column($plan['warnings'], 'message'));
		$this->assertContains(ImportMessages::partial(), $plan['notes']);

		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['total' => 4, 'applied' => 2, 'failed' => 2, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([['index' => 1, 'label' => ImportMessages::line(3), 'reason' => $plan['skipped'][0]['reason']],
			['index' => 2, 'label' => ImportMessages::line(4), 'reason' => $plan['skipped'][1]['reason']]], $receipt['failed']);
		$this->assertStringEndsWith(ImportMessages::recovery(), $receipt['message']);
		$this->assertContains(ImportMessages::cellsEmpty(2), $receipt['notes']);
		$this->assertSame([[11 => 'Gamma', 12 => 1.0, 13 => 1], [11 => 'Delta', 12 => null, 13 => null]], $this->added());
	}

	/** @return void a blank line that Tables counts as an error of a mandatory column is neither a row nor a surprise */
	public function testABlankLineIsNoRow(): void {
		$rig = $this->rig("Title,Amount\nGamma,1\n,\n,\nDelta,2\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame([2, 2, 0, 2], [$plan['rows']['inFile'], $plan['rows']['toAdd'], $plan['rows']['toSkip'], $plan['rows']['withoutData']]);
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([['total' => 2, 'applied' => 2, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], [ImportMessages::noUndo()]], [$receipt['batch'], $receipt['notes']]);
	}

	/** @return void a unique value taken by a row or by an earlier line leaves out the later line */
	public function testAUniqueValueIsTakenOnce(): void {
		$this->app->withRow(1, 5, [11 => 'Alpha', 23 => 'X1']);
		$rig = $this->rig("Title,Code\nGamma,X1\nDelta,X2\nEcho,X2\n");
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame([2 => 'Code: ' . RowBatchMessages::valueTaken(), 4 => 'Code: ' . RowBatchMessages::valueTaken()], array_column($plan['skipped'], 'reason', 'line'));
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([1, 2], [$receipt['batch']['applied'], $receipt['batch']['failed']]);
	}

	/** @return iterable<string, array{string, string, string}> file, its content and the refusal */
	public static function refusedFiles(): iterable {
		$rows = static fn (int $count): string => "Title\n" . str_repeat("a\n", $count);
		$wide = static fn (int $count): string => implode(',', array_map(static fn (int $n): string => 'T' . $n, range(1, $count)));
		yield 'another kind' => ['/a.ods', 'x', ImportRefusals::type()];
		yield 'a column of ids' => ['/a.csv', "id,Title\n5,Gamma\n", ImportRefusals::idColumn('A')];
		yield 'a column of ids with spaces' => ['/a.csv', "Title, ID \nGamma,5\n", ImportRefusals::idColumn('B')];
		yield 'a value without a title' => ['/a.csv', "Title,\nGamma,5\n", ImportRefusals::noTitle('B')];
		yield 'a title twice' => ['/a.csv', "Title,Title\nGamma,5\n", ImportRefusals::titleTwice('B', 'Title')];
		yield 'no known column' => ['/a.csv', "Room\nA\n", ImportRefusals::noColumn()];
		yield 'a mandatory column left out' => ['/a.csv', "Amount\n5\n", ImportRefusals::mandatoryColumn('Title')];
		yield 'only titles' => ['/a.csv', "Title,Amount\n", ImportRefusals::noRow()];
		yield 'an empty file' => ['/a.csv', '', ImportRefusals::noRow()];
		yield 'too many rows' => ['/a.csv', $rows(201), ImportRefusals::tooManyRows(201)];
		yield 'too many columns' => ['/a.csv', $wide(21) . "\n", ImportRefusals::tooManyColumns()];
		yield 'every row refused' => ['/a.csv', "Title,Amount\nGamma,5000\n", ImportRefusals::nothingToAdd(2, 'Amount: ' . ImportMessages::outOfRange())];
	}

	/** @param string $path file @param string $content its bytes @param string $refusal expected answer @return void */
	#[DataProvider('refusedFiles')]
	public function testAFileThatCannotBeImportedIsRefusedInThePlan(string $path, string $content, string $refusal): void {
		$rig = $this->rig($content, $path);
		$this->assertSame($refusal, $this->refusal(fn () => $rig->preview->preview(['path' => $path] + self::ARGUMENTS, 'alice')));
		$this->assertStringEndsWith('Nothing was changed.', $refusal);
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void the limits themselves are accepted */
	public function testTwoHundredRowsAndTwentyColumnsEnter(): void {
		$titles = ['Title', ...array_map(static fn (int $n): string => 'T' . $n, range(1, 19))];
		$rig = $this->rig(implode(',', $titles) . "\n" . str_repeat("a\n", 200));
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame([200, 19, 5], [$plan['rows']['toAdd'], count($plan['ignored']), count($plan['sample'])]);
		$this->assertSame(200, self::json($rig->handler->handle(self::confirmed($plan), 'alice'))['batch']['applied']);
	}

	/** @return void two columns of the table with the title, people, and a related table out of reach */
	public function testColumnsAFileCannotFill(): void {
		$rig = $this->rig("Title,Owner,Ref\nGamma,bob,7\n");
		$this->assertSame(['Owner' => ImportMessages::peopleColumn(), 'Ref' => RowWriteMessages::relationRefused()], array_column($rig->preview->preview(self::ARGUMENTS, 'alice')['ignored'], 'reason', 'title'));
		$this->app->grant('alice', 'table', 2, 'read');
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertSame(['row 7', [['line' => 2, 'file' => '7', 'stored' => 'row 7']]], [$plan['sample'][0]['cells'][1]['value'], $plan['differences'][0]['examples']], 'a number may be read as the id of a row');
		$this->app->withColumn(['id' => 25, 'tableId' => 1, 'title' => 'Title']);
		$this->assertSame(ImportRefusals::titleAmbiguous('Title'), $this->refusal(fn () => $rig->preview->preview(self::ARGUMENTS, 'alice')));
	}

	/** @return void a file outside every gate of files_read reads as missing, before and after the plan */
	public function testAFileThatMayNotBeReadIsMissing(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		unset($rig->files[self::FILE]);
		$this->assertSame(CommonMessages::notFound(), $this->refusal(fn () => $rig->preview->preview(self::ARGUMENTS, 'alice')));
		$this->assertSame(CommonMessages::notFound(), $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
		$this->assertSame([], $this->app->callsOf('ImportService', 'importV2'));
	}

	/** @return void who may read but not add rows, and who sees nothing, are refused */
	public function testTheRightToAddRowsIsNative(): void {
		$this->app->revoke('carol', 'table', 1)->grant('carol', 'table', 1, 'read');
		foreach (['carol', 'dave'] as $user) {
			$rig = ImportRig::of($this, $this->app, $user);
			$rig->files = [self::FILE => self::CSV];
			$this->assertSame(TablesMessages::notFound(), $this->refusal(fn () => $rig->preview->preview(self::ARGUMENTS, $user)));
		}
	}

	/** @return void a file, a column, a row or an audience that changed since the plan answers with a new plan */
	public function testAnyChangeSinceThePlanPlansAgain(): void {
		$changes = [
			'file' => function (ImportRig $rig): void {
				$rig->files[self::FILE] .= "Echo,1,,\n";
			},
			'column' => function (): void {
				$this->app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => 2000]);
			},
			'row' => function (): void {
				$this->app->withRow(1, 9, [11 => 'Somebody else']);
			},
			'title' => function (): void {
				$this->app->titles[1] = 'Renamed';
			},
			'audience' => function (): void {
				$this->app->sharing('table', 1, 'group', 'staff', 'read');
			},
		];
		foreach ($changes as $name => $change) {
			$rig = $this->rig(self::CSV);
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$change($rig);
			$new = $this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], 'alice'), $name);
			$this->assertSame(ImportMessages::changed(), $new['warnings'][0]['message']);
			$this->assertNotSame($plan['plan_state'], $new['plan_state']);
		}
		$this->assertSame([], $this->app->callsOf('ImportService', 'importV2'));
	}

	/** @return void a table others have waits for the shared confirmation, own or not */
	public function testATableOthersHaveNeedsTheSharedConfirmation(): void {
		$carol = ImportRig::of($this, $this->app, 'carol');
		$carol->files = [self::FILE => self::CSV];
		$foreign = $carol->preview->preview(self::ARGUMENTS, 'carol');
		$this->assertTrue($foreign['shared']);
		$this->assertContains(RowWriteMessages::shared(), $foreign['notes']);
		$this->assertSame('shared', self::json($carol->handler->handle(self::confirmed($foreign), 'carol'))['scope']);

		$this->app->sharing('table', 1, 'group', 'staff', 'read');
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertContains(ImportMessages::sharedOwn(), $plan['notes']);
		$request = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['shared', ImportMessages::sharedOwn()], [$request['scope'], $request['message']]);
		$this->assertSame([5, 6], $this->app->rowIds(1));
		$this->assertSame(2, self::json($rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], 'alice'))['rowsCounted']);

		$this->app->unknownAudience = 'shares';
		$unknown = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->assertTrue($unknown['shared']);
		$this->assertContains(DeletionMessages::audienceIncomplete(), $unknown['notes']);
	}

	/** @return void a grant taken back, a server without room for the copy and a missing service import nothing */
	public function testNothingStartsWhenTheLastChecksFail(): void {
		$cases = [
			RowBatchMessages::accessChanged() => static fn (ImportRig $rig) => $rig->admits = false,
			ImportMessages::notStarted() => static fn (ImportRig $rig) => $rig->serviceMissing = true,
			ImportMessages::notStarted() . ' ' => static fn (ImportRig $rig) => $rig->data->full = true,
		];
		foreach ($cases as $message => $arrange) {
			$rig = $this->rig(self::CSV);
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$arrange($rig);
			$this->assertSame(trim($message), $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
			$this->assertSame([[], [], $plan['plan_state']], [$rig->held, $rig->data->files, $rig->preview->preview(self::ARGUMENTS, 'alice')['plan_state']], 'the approval is still good');
		}
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void an import that breaks off is uncertain, says what the table had and has, and is not tried again */
	public function testAnImportThatBreaksOffIsUncertain(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->beforeLine = static fn (int $line) => $line === 3 ? throw new \RuntimeException('database gone') : null;
		try {
			$rig->handler->handle(self::confirmed($plan), 'alice');
			$this->fail('an import without an answer is no success');
		} catch (UncertainWriteFailure $failure) {
			$this->assertSame(ImportMessages::uncertain() . ' ' . ImportMessages::totals(2, 3), $failure->getMessage());
		}
		$this->assertCount(1, $this->app->callsOf('ImportService', 'importV2'));
		$this->assertSame([], $rig->held);
	}

	/** @return void a confirmation without the state of a plan, and a call that ran out of time, do nothing */
	public function testAConfirmationNeedsItsPlanAndTime(): void {
		$rig = $this->rig(self::CSV);
		$this->refusal(fn () => $rig->handler->handle(self::ARGUMENTS + ['confirm' => true], 'alice'));
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$slow = $this->rig(self::CSV);
		$slow->onInspect = static function () use ($slow): void {
			$slow->now = 10_000.0;
		};
		$this->assertSame(BatchMessages::nothingInTime(), $this->refusal(fn () => $slow->handler->handle(self::confirmed($plan), 'alice')));
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void the readable plan names everything, keeps the text of others inert and marks each line of the card */
	public function testThePlanIsReadableAndInert(): void {
		$rig = $this->rig("Title,Amount,**Room**\n\"[x](http://evil)\",\"1,5\",A\nBig,5000,B\n");
		$this->app->titles[1] = "Evil\u{202E} table";
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$module = TablesHandlers::module($this, TablesScene::app());
		$text = PlanRenderer::render($module, 'tables_import_file', $plan);
		foreach (['`table 1`', '`' . self::FILE . '`', '**Title** \[x\]\(http\://evil)', 'Column C is ignored, **\*\*Room\*\***', 'Line 3 will be left out: Amount: ',
			'line 2: 1,5 → 1', ImportMessages::noUndo(), ImportMessages::plan(), ImportMessages::willSkip(1)] as $shown) {
			$this->assertStringContainsString($shown, $text);
		}
		$this->assertStringNotContainsString("\u{202E}", $text);
		$chat = static fn (array $plan): bool => PlanRenderer::result($module, 'tables_import_file', $plan, true, false)['structuredContent'][PlanCard::KEY]['replyInChat'] ?? false;
		$this->app->titles = [];
		$this->assertFalse($chat($this->rig("Title,Amount\nGamma,1\n")->preview->preview(self::ARGUMENTS, 'alice')));
		$this->assertTrue($chat($this->rig("Title,Amount\n\"Gamma  two\",1\n")->preview->preview(self::ARGUMENTS, 'alice')), 'the card cannot show two spaces');
	}
}
