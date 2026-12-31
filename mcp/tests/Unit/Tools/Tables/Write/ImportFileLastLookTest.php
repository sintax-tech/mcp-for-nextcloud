<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Mcp\Batch\BatchMessages;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals, RowBatchMessages};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{FakeTablesWriteApp, ImportCalls, ImportRig, WriteScene};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** tables_import_file: what is looked at right before Tables starts, what is compared once it is done, and the lines and the memory that count. */
final class ImportFileLastLookTest extends TestCase {
	use ImportCalls;

	private const FILE = '/Docs/events.csv';
	private const ARGUMENTS = ['table_id' => 1, 'path' => self::FILE];
	private const CSV = "Title,Amount\nGamma,25\nDelta,30\n";
	private const ALL_UNCERTAIN = ['total' => 2, 'applied' => 0, 'failed' => 0, 'uncertain' => 2, 'not_attempted' => 0];

	private FakeTablesWriteApp $app;

	/** @return void the write scene, on a version whose importer is known */
	protected function setUp(): void {
		$this->app = WriteScene::app('2.5.0');
	}

	/** @return void after a minute of preparation, and without the right to read the file, Tables does not start and the approval is still good */
	public function testTheTimeAndTheFileAreCheckedRightBeforeTheImport(): void {
		foreach ([
			BatchMessages::nothingInTime() => static fn (ImportRig $rig) => $rig->now += 60.0,
			CommonMessages::notFound() => static fn (ImportRig $rig) => $rig->files = [],
		] as $message => $change) {
			$rig = $this->rig(self::CSV);
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$rig->beforeImport = function () use ($rig, $change): void {
				$this->assertCount(1, $rig->data->files, 'the copy is there already');
				$change($rig);
			};
			$this->assertSame($message, $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
			$this->assertSame([[], [], []], [$this->app->callsOf('ImportService', 'importV2'), $rig->data->files, $rig->held]);
			$rig->files = [self::FILE => self::CSV];
			$this->assertSame($plan['plan_state'], $rig->preview->preview(self::ARGUMENTS, 'alice')['plan_state']);
		}
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void storing that the approval is used can take time too, and everything is looked at after it */
	public function testNothingIsLeftToWaitForAfterTheLastLook(): void {
		foreach ([
			BatchMessages::nothingInTime() => static fn (ImportRig $rig) => $rig->now += 60.0,
			CommonMessages::notFound() => static fn (ImportRig $rig) => $rig->files = [],
			RowBatchMessages::accessChanged() => static fn (ImportRig $rig) => $rig->admits = false,
		] as $message => $change) {
			$rig = $this->rig(self::CSV);
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$rig->onCount = static function () use ($rig, $change): void {
				$rig->onCount = null;
				$change($rig);
			};
			$this->assertSame($message, $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
			$this->assertSame([[], [], []], [$this->app->callsOf('ImportService', 'importV2'), $rig->data->files, $rig->held]);
			$rig->files = [self::FILE => self::CSV];
			$this->assertSame($plan['plan_state'], $rig->preview->preview(self::ARGUMENTS, 'alice')['plan_state'], 'the approval is still good');
		}
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return iterable<string, array{\Closure(ImportRig): mixed}> what is under the path once the copy was made */
	public static function substitutes(): iterable {
		yield 'another file with the same bytes' => [static fn (ImportRig $rig) => $rig->fileIds = [self::FILE => 71]];
		yield 'another file' => [static fn (ImportRig $rig) => [$rig->fileIds, $rig->files] = [[self::FILE => 71], [self::FILE => "Title,Amount\nOther,1\n"]]];
		yield 'the same file with other bytes of the same size' => [static fn (ImportRig $rig) => $rig->files = [self::FILE => strtr(self::CSV, ['25' => '26'])]];
	}

	/** @param \Closure(ImportRig): mixed $change exchange @return void the right to read one file says nothing about another one in its place */
	#[DataProvider('substitutes')]
	public function testAnotherFileUnderThePathPlansAgain(\Closure $change): void {
		$rig = $this->rig(self::CSV);
		$rig->etag = 'same';
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->beforeImport = static fn () => $change($rig);
		$new = $this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan), 'alice'), 'the file was exchanged');
		$this->assertSame(ImportMessages::changed(), $new['warnings'][0]['message']);
		$this->assertSame($new['plan_state'], $rig->preview->preview(self::ARGUMENTS, 'alice')['plan_state'], 'the new plan can be confirmed');
		$this->assertSame([[], [], [5, 6]], [$this->app->callsOf('ImportService', 'importV2'), $rig->data->files, $this->app->rowIds(1)]);
	}

	/** @return iterable<string, array{bool, \Closure(FakeTablesWriteApp): mixed}> whether the table is shared before, and what changes while Tables adds the rows */
	public static function audiences(): iterable {
		yield 'the first share' => [false, static fn (FakeTablesWriteApp $app) => $app->sharing('table', 1, 'group', 'staff', 'read')];
		yield 'one more share' => [true, static fn (FakeTablesWriteApp $app) => $app->sharing('table', 1, 'link', 'public', 'read')];
		yield 'an application' => [true, static fn (FakeTablesWriteApp $app) => $app->withApplication(3, 'Desk', ['bob'], [], [1])];
		yield 'shares nobody can read' => [true, static fn (FakeTablesWriteApp $app) => $app->unknownAudience = 'shares'];
	}

	/** @param bool $shared others have the table before @param \Closure(FakeTablesWriteApp): mixed $change what somebody else does @return void nobody agreed to that audience, so no line is called applied */
	#[DataProvider('audiences')]
	public function testAnAudienceThatChangesMeanwhileLeavesTheResultUncertain(bool $shared, \Closure $change): void {
		if ($shared) {
			$this->app->sharing('table', 1, 'group', 'crew', 'read');
		}
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->beforeLine = fn (int $line) => $line === 3 ? $change($this->app) : null;
		$receipt = self::json($rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], 'alice'));
		$this->assertSame([self::ALL_UNCERTAIN, 2, ImportMessages::audienceChanged()], [$receipt['batch'], $receipt['rowsCounted'], $receipt['notes'][0]]);
		$this->assertNotContains(ImportMessages::linesUnknown(), $receipt['notes']);
		$this->assertStringEndsWith(ImportMessages::recovery(), $receipt['message']);
	}

	/** @return void one more member of an application that already had the table is another audience, in a table of somebody else too */
	public function testANewMemberOfAnApplicationIsAnotherAudience(): void {
		foreach (['alice', 'carol'] as $user) {
			$this->app = WriteScene::app('2.5.0')->withApplication(3, 'Desk', ['bob'], [], [1]);
			$rig = ImportRig::of($this, $this->app, $user);
			$rig->files = [self::FILE => self::CSV];
			$confirm = static fn (array $plan): array => self::json($rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], $user));
			$this->app->beforeLine = fn (int $line) => $line === 3 ? $this->app->withApplication(3, 'Desk', ['bob', 'dave'], [], [1]) : null;
			$receipt = $confirm($rig->preview->preview(self::ARGUMENTS, $user));
			$this->assertSame([self::ALL_UNCERTAIN, ImportMessages::audienceChanged()], [$receipt['batch'], $receipt['notes'][0]], $user);

			$plan = $rig->preview->preview(self::ARGUMENTS, $user);
			$this->app->beforeLine = null;
			$rig->beforeImport = fn () => $this->app->withApplication(3, 'Desk', ['bob'], [], [1]);
			$this->assertChanged(static fn () => $confirm($plan), 'a member left');
			$rig->beforeImport = null;
			$this->assertSame(2, $confirm($rig->preview->preview(self::ARGUMENTS, $user))['batch']['applied'], 'nobody came or left');
		}
	}

	/** @return iterable<string, array{string, string}> what cannot be read, and who imports */
	public static function unreadable(): iterable {
		foreach (['shares', 'applications', 'members'] as $unknown) {
			foreach (['alice', 'carol'] as $user) {
				yield "$unknown, $user" => [$unknown, $user];
			}
		}
	}

	/**
	 * @param string $unknown what cannot be read before nor after
	 * @param string $user owner of the table, or somebody who may add rows to it
	 * @return void an audience nobody knows is told, needs the second agreement and never counts as the same one, with a new member meanwhile
	 */
	#[DataProvider('unreadable')]
	public function testAnAudienceThatCannotBeReadIsNeverTheSame(string $unknown, string $user): void {
		$this->app->withApplication(3, 'Desk', ['bob'], [], [1])->unknownAudience = $unknown;
		$rig = ImportRig::of($this, $this->app, $user);
		$rig->files = [self::FILE => self::CSV];
		$plan = $rig->preview->preview(self::ARGUMENTS, $user);
		$this->assertTrue($plan['shared']);
		$this->assertContains(ImportMessages::audienceIncomplete(), $plan['notes']);
		$this->assertTrue(self::json($rig->handler->handle(self::confirmed($plan), $user))['requiresConfirmation']);
		$this->assertSame([], $this->app->callsOf('ImportService', 'importV2'));

		$this->app->beforeLine = fn (int $line) => $line === 3 ? $this->app->withApplication(3, 'Desk', ['bob', 'dave'], [], [1]) : null;
		$receipt = self::json($rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], $user));
		$this->assertSame([self::ALL_UNCERTAIN, 2], [$receipt['batch'], $receipt['rowsCounted']]);
		$this->assertSame([ImportMessages::audienceChanged(), ImportMessages::audienceIncomplete()], array_slice($receipt['notes'], 0, 2));
	}

	/** @return void one more person with a share between the plan and the call is another plan, although the table was shared before */
	public function testAnotherShareOfASharedTablePlansAgain(): void {
		$this->app->sharing('table', 1, 'group', 'crew', 'read');
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->beforeImport = fn () => $this->app->sharing('table', 1, 'group', 'staff', 'read');
		$this->assertChanged(fn () => $rig->handler->handle(self::confirmed($plan) + ['confirm_shared' => true], 'alice'), 'the audience changed');
		$this->assertSame([], $this->app->callsOf('ImportService', 'importV2'));
	}

	/** @return void an equal row the same user adds elsewhere at the same time is not the one of the file */
	public function testAnEqualRowFromElsewhereIsNotApplied(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$this->app->beforeLine = function (int $line): void {
			if ($line === 3) {
				$this->app->withRow(1, 5000, [11 => 'Delta', 12 => 30.0], createdBy: 'alice');
				$this->app->sink = 'refuse';
			}
		};
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(['total' => 2, 'applied' => 1, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 0], $receipt['batch']);
		$this->assertContains(ImportMessages::linesUnknown(), $receipt['notes']);
		$this->assertSame(['OCA\\Tables\\Event\\RowAddedEvent' => []], $rig->listeners, 'nothing listens afterwards');
	}

	/** @return void a row another app adds in the same process, while Tables tells it about the first one, does not stand for a line Tables refused */
	public function testARowOfAnotherActionInTheSameProcessIsNotApplied(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$told = $this->app->rowAdded;
		$this->app->rowAdded = function (int $tableId, int $id) use ($told): void {
			$told($tableId, $id);
			$this->app->withRow(1, 5000, [11 => 'Delta', 12 => 30.0], createdBy: 'alice');
			$told(1, 5000);
			$this->app->sink = 'refuse';
		};
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame([self::ALL_UNCERTAIN, 1], [$receipt['batch'], $receipt['rowsCounted']]);
		$this->assertContains(ImportMessages::linesUnknown(), $receipt['notes']);
	}

	/** @return void rows announced for another table, of somebody else or from before the plan are left aside, and the lines are still known */
	public function testAnnouncedRowsThatCannotBeOfTheImportAreLeftAside(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$told = $this->app->rowAdded;
		$this->app->beforeLine = function (int $line) use ($told): void {
			$this->app->withRow(1, 1000 * $line, [11 => 'Gamma', 12 => 25.0], createdBy: 'carol');
			$told(1, 1000 * $line);
			$told(2, 9000 + $line);
			$told(1, 6);
		};
		$this->assertSame(['total' => 2, 'applied' => 2, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], self::json($rig->handler->handle(self::confirmed($plan), 'alice'))['batch']);
	}

	/** @return void more rows than lines cannot be told apart, so none is called applied */
	public function testMoreRowsThanLinesAreUncertain(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$told = $this->app->rowAdded;
		$this->app->beforeLine = function (int $line) use ($told): void {
			$this->app->withRow(1, 1000 * $line, [11 => 'Gamma', 12 => 25.0], createdBy: 'alice');
			$told(1, 1000 * $line);
		};
		$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
		$this->assertSame(self::ALL_UNCERTAIN, $receipt['batch']);
		$this->assertContains(ImportMessages::linesUnknown(), $receipt['notes']);
	}

	/** @return void a line with a value in an ignored column counts toward the limit, and a line without any does not */
	public function testLinesWithValuesInIgnoredColumnsCount(): void {
		$file = static fn (int $lines): string => "Title,Room\nGamma,A\n" . str_repeat(",B\n", $lines) . ",\n";
		$rig = $this->rig($file(200));
		$this->assertSame(ImportRefusals::tooManyRows(201), $this->refusal(fn () => $rig->preview->preview(self::ARGUMENTS, 'alice')));
		foreach ([true, false] as $mandatory) {
			$this->app = WriteScene::app('2.5.0')->withColumn(['id' => 11, 'tableId' => 1, 'title' => 'Title', 'mandatory' => $mandatory]);
			$rig = $this->rig($file(199));
			$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
			$this->assertSame(['inFile' => 200, 'toAdd' => 1, 'toSkip' => 199, 'withoutData' => 1, 'inTable' => 2], $plan['rows']);
			$this->assertSame(['line' => 3, 'reason' => ImportMessages::onlyIgnored()], $plan['skipped'][0]);
			$this->assertContains(ImportMessages::linesOutside(199), $plan['notes']);
			$receipt = self::json($rig->handler->handle(self::confirmed($plan), 'alice'));
			$this->assertSame(['total' => 200, 'applied' => 1, 'failed' => 199, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch'], $mandatory ? 'Tables counts errors' : 'Tables counts nothing');
		}
	}

	/** @return void a sheet the server has no memory for is refused in the plan and before the import */
	public function testASheetTheMemoryIsTooSmallForIsRefused(): void {
		$rig = $this->rig(self::CSV);
		$plan = $rig->preview->preview(self::ARGUMENTS, 'alice');
		$rig->memory = 3 * 1024 * 1024;
		$rig->reads = 0;
		$this->assertSame(ImportRefusals::memory(), $this->refusal(fn () => $rig->preview->preview(self::ARGUMENTS, 'alice')));
		$this->assertSame(ImportRefusals::memory(), $this->refusal(fn () => $rig->handler->handle(self::confirmed($plan), 'alice')));
		$this->assertSame([0, [], [5, 6]], [$rig->reads, $this->app->callsOf('ImportService', 'importV2'), $this->app->rowIds(1)], 'not even the bytes were read');
	}
}
