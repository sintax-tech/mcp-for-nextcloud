<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicy, PlanCard, PlanChanged, PlanRenderer, PlanState, PlanText, WriteCardResult};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Tables\Integration\RowBatchLock;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, RowWriteMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Tools\CreateRows;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{CreateRowsRig, FakeTablesWriteApp, TablesHandlers, TablesScene, WriteScene};
use PHPUnit\Framework\TestCase;

/** A list of new rows: one plan, one confirmation, no repeated effect, and a receipt that accounts for every row. */
final class CreateRowsTest extends TestCase {
	private const TOOL = 'tables_create_rows';

	private FakeTablesWriteApp $app;
	private CreateRowsRig $rig;

	/** @return void the write scene as its owner */
	protected function setUp(): void {
		$this->app = WriteScene::app();
		$this->rig = CreateRowsRig::of($this, $this->app);
	}

	/** @return void the tool uses the create grant, needs its capability and can never skip its confirmation */
	public function testTheToolUsesTheCreateGrantAndAlwaysConfirms(): void {
		require_once __DIR__ . '/../../../../Integration/Compat/LegacyCatalogContract.php';
		$definition = CreateRows::definition();
		$this->assertSame([$definition->name => $definition->operation], LegacyCatalogContract::TABLES_TOOLS_1_8_0);
		$this->assertSame(['tables.row_batch_api'], $definition->requires);
		$this->assertStringNotContainsString(self::TOOL, (string)json_encode(ConfirmationPolicy::OPERATIONS));
	}

	/** @return void twenty rows take one plan and one confirmation, go in in order and come back with their ids */
	public function testTwentyRowsTakeOnePlanAndOneConfirmation(): void {
		$this->app->titles[1] = 'Clients';
		$arguments = $this->rows(range(1, 20));
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->assertSame([], $this->app->callsOf('RowService', 'create'), 'the plan writes nothing');
		$this->assertSame([], $this->rig->taken, 'the plan takes no lock');
		$this->assertSame([20, 2, 'Clients', 19], [$plan['count'], $plan['rowsInTable'], $plan['tableName'], $plan['items'][19]['index']]);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), self::TOOL, $plan);
		$this->assertStringContainsString('Create 20 rows in “Clients”', $text);
		$this->assertStringContainsString("\n- Rows in the table now: 2\n- 1: **Title** Row 1; **Amount** 1", $text);
		$this->assertStringContainsString("\n- 20: **Title** Row 20; **Amount** 20", $text);
		$this->assertStringContainsString('This is not all or nothing', $text);

		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 20, 'applied' => 20, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame(range(1002, 1021), array_column($receipt['applied'], 'rowId'));
		$this->assertSame(['index' => 6, 'label' => 'Row 7, 7', 'rowId' => 1008], $receipt['applied'][6]);
		$this->assertSame('Row 7', $this->app->row(1, 1008)['data'][11]);
		$this->assertSame(['Clients', ['tableId' => 1, 'url' => TablesScene::BASE . '#/table/1']], [$receipt['title'], $receipt['target']]);
		$this->assertSame([[RowBatchLock::KEY_PREFIX . '1'], []], [$this->rig->taken, $this->rig->held]);
	}

	/** @return void each row is created with the very call and cells of the single tool, through a table and through a view */
	public function testARowIsWrittenAsTheSingleToolWritesIt(): void {
		foreach ([['table_id' => 1], ['view_id' => 41]] as $target) {
			$cells = [['column_id' => 11, 'value' => 'One'], ['column_id' => 15, 'value' => [10, 1]], ['column_id' => 16, 'value' => true]];
			$single = WriteScene::app();
			$flow = \OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesWriteWiring::flow($this, $single, 'alice');
			$plan = $flow->preview('tables_create_row', $target + ['cells' => $cells], 'alice', false);
			$flow->handle('tables_create_row', $target + ['cells' => $cells, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', false);
			$this->setUp();
			$arguments = $target + ['rows' => [['cells' => $cells]]];
			$receipt = $this->confirm($arguments, $this->rig->preview->preview($arguments, 'alice'));
			if (isset($target['view_id'])) {
				\OCA\Mcp\Tests\Unit\Contract\Oracle\GoldenFile::assertMatches($this,
					__DIR__ . '/../../../Contract/effects/activity.tables-create-rows-in-view.json',
					['tool' => 'tables_create_rows', 'receipt' => $receipt]);
			}
			$this->assertSame($single->callsOf('RowService', 'create'), $this->app->callsOf('RowService', 'create'));
			$this->assertSame($single->row(1, 1002), $this->app->row(1, 1002));
		}
	}

	/** @return void one row that cannot be created refuses the list and names it; nothing is written, in the plan or when confirmed */
	public function testOneBadRowRefusesTheList(): void {
		$this->app->grant('alice', 'table', 2, 'read');
		foreach ([
			[12, 5000, RowWriteMessages::valueRefused()],
			[14, null, RowWriteMessages::mandatoryMissing()],
			[99, 'x', RowWriteMessages::columnRefused()],
			[21, 404, RowWriteMessages::valueRefused()],
		] as [$column, $value, $reason]) {
			$arguments = $this->rows(range(1, 8));
			$arguments['rows'][6]['cells'] = $column === 14 ? [['column_id' => 12, 'value' => 1]] : [['column_id' => 11, 'value' => 'Bad'], ['column_id' => $column, 'value' => $value]];
			$expected = 'Item 7 (rows[6]): ' . $reason . ' Nothing was changed.';
			$this->assertSame($expected, $this->refusal(fn () => $this->rig->preview->preview($arguments, 'alice')));
			$this->assertSame($expected, $this->refusal(fn () => $this->confirm($arguments, ['plan_state' => 'x'])));
		}
		$this->assertSame([5, 6], $this->app->rowIds(1));
		$this->assertSame([], $this->rig->held);
	}

	/** @return void malformed lists are invalid calls that say where, and a longer list says how to go on */
	public function testMalformedListsAreInvalidCalls(): void {
		$cell = [['column_id' => 11, 'value' => 'a']];
		$cases = [
			['rows', RowBatchMessages::rowsRule(), $this->rows(range(1, 31))],
			['rows', RowBatchMessages::rowsRule(), ['table_id' => 1, 'rows' => []]],
			['rows[1]', RowWriteMessages::cellsRule(), ['table_id' => 1, 'rows' => [['cells' => $cell], ['cells' => $cell, 'extra' => 1]]]],
			['rows[1].cells', RowWriteMessages::cellsRule(), ['table_id' => 1, 'rows' => [['cells' => $cell], ['cells' => []]]]],
			['rows[1].cells[0].column_id', RowWriteMessages::cellsRule(), ['table_id' => 1, 'rows' => [['cells' => $cell], ['cells' => [['column_id' => 0, 'value' => 1]]]]]],
			['arguments', TablesMessages::oneOfTableOrView(), ['table_id' => 1, 'view_id' => 41, 'rows' => [['cells' => $cell]]]],
			['plan_state', 'required with confirm: true; send the plan_state of the plan', $this->rows([1]) + ['confirm' => true]],
		];
		foreach ($cases as [$field, $rule, $arguments]) {
			try {
				isset($arguments['confirm']) ? $this->rig->handler->handle($arguments, 'alice') : $this->rig->preview->preview($arguments, 'alice');
				$this->fail($field . ' was accepted');
			} catch (ArgumentValidationException $refusal) {
				$this->assertSame(['field' => $field, 'rule' => $rule], $refusal->details());
			}
		}
		$this->assertSame(30, $this->rig->preview->preview($this->rows(range(1, 30)), 'alice')['count']);
		$this->assertStringContainsString('import', RowBatchMessages::rowsRule());
	}

	/** @return void the same approval used again finds more rows, writes nothing and answers with the new plan */
	public function testARepeatedApprovalWritesNothing(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->confirm($arguments, $plan);
		$new = $this->changed($arguments, $plan);
		$this->assertSame([4, RowBatchMessages::changed()], [$new['rowsInTable'], $new['warnings'][0]['message']]);
		$this->assertNotSame($plan['plan_state'], $new['plan_state']);
		$this->assertCount(4, $this->app->rowIds(1));
	}

	/** @return void a second list at the same time is refused by the lock, before its plan is even compared */
	public function testASecondListAtTheSameTimeIsRefused(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$refusals = [];
		$this->app->afterCreate = function () use ($arguments, $plan, &$refusals): void {
			$this->app->afterCreate = null;
			$refusals[] = $this->refusal(fn () => $this->confirm($arguments, $plan));
		};
		$this->assertSame(2, $this->confirm($arguments, $plan)['batch']['applied']);
		$this->assertSame([RowBatchMessages::busy()], $refusals);
		$this->assertCount(4, $this->app->rowIds(1));
		$this->assertSame(RowBatchLock::KEY_PREFIX . '1', $this->rig->taken[0]);
	}

	/** @return void where the locking of the server excludes nobody a confirmed list is refused before any write */
	public function testAListNeedsALockThatExcludes(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->rig->locking = false;
		$this->assertSame(RowBatchMessages::lockingUnavailable(), $this->refusal(fn () => $this->confirm($arguments, $plan)));
		$this->assertSame([[RowBatchLock::KEY_PREFIX . '1'], []], [$this->rig->taken, $this->app->callsOf('RowService', 'create')]);
		$this->rig->locking = true;
		$this->assertSame(2, $this->confirm($arguments, $plan)['batch']['applied']);
	}

	/**
	 * The known limit, kept on purpose: when somebody deleted as many rows as the first call added, the total matches the
	 * approval again and nothing native tells the two apart.
	 *
	 * @return void
	 */
	public function testAnApprovalIsValidAgainWhenAsManyRowsWereDeleted(): void {
		$arguments = $this->rows([1]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->confirm($arguments, $plan);
		$this->app->withoutRow(1, 5);
		$this->assertSame(1, $this->confirm($arguments, $plan)['batch']['applied']);
	}

	/** @return void a column changed after the plan gives a new plan and writes nothing */
	public function testAColumnChangedAfterThePlanGivesANewPlan(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->raiseLimit();
		$this->changed($arguments, $plan);
		$this->assertCount(2, $this->app->rowIds(1));
	}

	/** @return void a column changed or an access lost between two rows stops the list; the rows done stay and are listed */
	public function testAChangeBetweenTwoRowsStopsTheList(): void {
		$this->app->grant('carol', 'table', 1, 'create', 'read');
		$rig = CreateRowsRig::of($this, $this->app, 'carol');
		foreach ([
			[$this->raiseLimit(...), RowBatchMessages::targetChanged()],
			[fn () => $this->app->revoke('carol', 'table', 1), TablesMessages::notFound()],
		] as [$change, $reason]) {
			$arguments = $this->rows([1, 2, 3]) + ['confirm_shared' => true];
			$before = count($this->app->rowIds(1));
			$plan = $rig->preview->preview($arguments, 'carol');
			$this->app->afterCreate = $change;
			$receipt = $this->answer($rig->handler->handle($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'carol'));
			$this->app->afterCreate = null;
			$this->assertSame([1, 2, $reason], [$receipt['batch']['applied'], $receipt['batch']['not_attempted'], $receipt['stopped']]);
			$this->assertCount($before + 1, $this->app->rowIds(1));
			$this->assertArrayNotHasKey('title', $receipt, 'the receipt does not describe a table the user may have lost');
			$this->assertSame([], $rig->held);
		}
	}

	/** @return void a unique value another row has refuses the list, one given twice too, and neither is written */
	public function testAUniqueValueIsKnownBeforeAnythingIsWritten(): void {
		$this->app->withRow(1, 7, [11 => 'Old', 23 => 'A-1']);
		$list = static fn (string ...$codes): array => ['table_id' => 1, 'rows' => array_map(static fn (string $code): array =>
			['cells' => [['column_id' => 11, 'value' => 'New'], ['column_id' => 23, 'value' => $code]]], $codes)];
		$this->assertSame('Item 2 (rows[1]): ' . RowBatchMessages::valueTaken() . ' Nothing was changed.',
			$this->refusal(fn () => $this->rig->preview->preview($list('B-1', 'A-1'), 'alice')));
		$this->assertSame('Item 3 (rows[2]): ' . RowBatchMessages::valueRepeated(0) . ' Nothing was changed.',
			$this->refusal(fn () => $this->rig->preview->preview($list('B-1', 'C-1', 'B-1'), 'alice')));
		// A database may hold these as equal, so the list never gets as far as writing the first of them.
		foreach (['b-1', 'B-1  ', "\u{C9}T\u{C9}"] as $equal) {
			$this->assertSame('Item 2 (rows[1]): ' . RowBatchMessages::valueRepeated(0) . ' Nothing was changed.',
				$this->refusal(fn () => $this->rig->preview->preview($list($equal === "\u{C9}T\u{C9}" ? "\u{E9}t\u{E9}" : 'B-1', $equal), 'alice')));
		}
		$this->assertSame([], $this->app->callsOf('RowService', 'create'));

		// What equals a value the table has is for Tables to say, as in a single creation; a value taken meanwhile leaves out its row only.
		$arguments = $list('B-1', 'a-1', 'C-1');
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->app->afterCreate = function (): void {
			$this->app->withRow(1, 8, [23 => 'a-1']);
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([2, 1, 0, 0], array_values(array_slice($receipt['batch'], 1)));
		$this->assertSame([['index' => 1, 'label' => 'New, a-1', 'reason' => RowBatchMessages::valueTaken()]], $receipt['failed']);
		$this->assertArrayNotHasKey('stopped', $receipt);
	}

	/** @return void a unique value a view fills in by itself is checked too, and neither it nor its column is named */
	public function testAHiddenUniqueValueOfAViewIsKnownBeforeAnythingIsWritten(): void {
		$this->app->withView(42, 1, [11], [], '[[{"columnId":23,"operator":"is-equal","value":"HID-9"}]]');
		$list = static fn (int $count): array => ['view_id' => 42, 'rows' => array_fill(0, $count, ['cells' => [['column_id' => 11, 'value' => 'New']]])];
		$this->assertSame('Item 2 (rows[1]): ' . RowBatchMessages::hiddenValueTaken() . ' Nothing was changed.',
			$this->refusal(fn () => $this->rig->preview->preview($list(2), 'alice')));
		$plan = $this->rig->preview->preview($list(1), 'alice');
		$this->assertStringNotContainsString('HID-9', (string)json_encode($plan));
		$this->assertSame(1, $this->confirm($list(1), $plan)['batch']['applied']);
		$taken = 'Item 1 (rows[0]): ' . RowBatchMessages::hiddenValueTaken() . ' Nothing was changed.';
		$this->assertSame($taken, $this->refusal(fn () => $this->rig->preview->preview($list(1), 'alice')));
		$this->assertSame($taken, $this->refusal(fn () => $this->confirm($list(1), $plan)));
		$this->assertCount(1, $this->app->callsOf('RowService', 'create'));
	}

	/** @return void a row without its unique cell holds the default of the column for the rows after it, as Tables reads it */
	public function testADefaultOfAUniqueColumnCountsForTheRowsAfterIt(): void {
		$this->app->withColumn(['id' => 23, 'tableId' => 1, 'title' => 'Code', 'textUnique' => true, 'textDefault' => 'none']);
		$without = ['cells' => [['column_id' => 11, 'value' => 'New']]];
		$with = ['cells' => [['column_id' => 11, 'value' => 'New'], ['column_id' => 23, 'value' => 'none']]];
		$this->app->withoutRow(1, 5)->withoutRow(1, 6);
		$this->assertSame('Item 2 (rows[1]): ' . RowBatchMessages::valueRepeated(0) . ' Nothing was changed.',
			$this->refusal(fn () => $this->rig->preview->preview(['table_id' => 1, 'rows' => [$without, $with]], 'alice')));
		$this->assertSame(2, $this->rig->preview->preview(['table_id' => 1, 'rows' => [$without, $without]], 'alice')['count']);
	}

	/** @return void an empty default is a value like any other: an omitted cell and an empty one collide in either order, before anything is written */
	public function testAnEmptyDefaultOfAUniqueColumnCountsInAnyOrder(): void {
		$this->app->withColumn(['id' => 23, 'tableId' => 1, 'title' => 'Code', 'textUnique' => true, 'textDefault' => '']);
		$this->app->withoutRow(1, 5)->withoutRow(1, 6);
		$without = ['cells' => [['column_id' => 11, 'value' => 'New']]];
		$empty = ['cells' => [['column_id' => 11, 'value' => 'New'], ['column_id' => 23, 'value' => '']]];
		$preview = fn (array ...$rows): array => $this->rig->preview->preview(['table_id' => 1, 'rows' => $rows], 'alice');
		$repeated = 'Item 2 (rows[1]): ' . RowBatchMessages::valueRepeated(0) . ' Nothing was changed.';
		foreach ([[$without, $empty], [$empty, $without], [$empty, $empty]] as $rows) {
			$this->assertSame($repeated, $this->refusal(fn () => $preview(...$rows)));
		}
		$this->assertSame(2, $preview($without, $without)['count']);
		// Without any default, Tables does not read an omitted cell as an empty text.
		$this->app->withColumn(['id' => 23, 'tableId' => 1, 'title' => 'Code', 'textUnique' => true, 'textDefault' => null]);
		$this->assertSame(2, $preview($without, $empty)['count']);
		$this->assertSame([], $this->app->callsOf('RowService', 'create'));
	}

	/** @return void equal rows are allowed, and the plan says which ones they are whatever the order of their cells */
	public function testEqualRowsAreNamedInThePlan(): void {
		$arguments = $this->rows([1, 2, 1, 2, 3]);
		$arguments['rows'][2]['cells'] = array_reverse($arguments['rows'][2]['cells']);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->assertSame([['message' => 'These rows of the list are equal: 1, 3; 2, 4. Each one will be created.']], $plan['warnings']);
		$this->assertSame(5, $this->confirm($arguments, $plan)['batch']['applied']);
		$this->assertArrayNotHasKey('warnings', $this->rig->preview->preview($this->rows([1, 2]), 'alice'));
	}

	/** @return void a creation Tables does not confirm is uncertain, never repeated, and ends the call */
	public function testAnUnconfirmedRowEndsTheCall(): void {
		$arguments = $this->rows([1, 2, 3]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->app->afterCreate = function (): void {
			$this->app->sink = 'failAfter';
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([1, 0, 1, 1], array_values(array_slice($receipt['batch'], 1)));
		$this->assertSame([1, RowWriteMessages::createUncertain()], [$receipt['uncertain'][0]['index'], $receipt['uncertain'][0]['reason']]);
		$this->assertSame(RowBatchMessages::stoppedUncertain(), $receipt['stopped']);
		$this->assertArrayNotHasKey('outcome', $receipt);
		$this->assertCount(2, $this->app->callsOf('RowService', 'create'));
		$this->assertStringNotContainsString('listener failed', (string)json_encode($receipt));

		$this->app->sink = 'ok';
		$this->app->afterCreate = null;
		$this->assertSame(4, $this->changed($arguments, $plan)['rowsInTable'], 'the same approval after a partial result writes nothing');
	}

	/** @return void without ten seconds left no further row starts; before the first one that is a plain refusal */
	public function testNoRowStartsWithoutTime(): void {
		$arguments = $this->rows([1, 2, 3]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->app->afterCreate = function (): void {
			$this->rig->now += 41.0;
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([1, 2, 'The time for this call ran out.', 'Table 1'], [$receipt['batch']['applied'], $receipt['batch']['not_attempted'], $receipt['stopped'], $receipt['title']]);

		$slow = $this->createStub(\OCP\Lock\ILockingProvider::class);
		$slow->method('acquireLock')->willReturnCallback(function (): void {
			$this->rig->now += 41.0;
		});
		$slow->method('isLocked')->willReturn(true);
		(new \ReflectionProperty($this->rig->handler, 'lock'))->setValue($this->rig->handler, new RowBatchLock($slow));
		$rows = count($this->app->rowIds(1));
		$this->assertSame('The time for this call ran out. Nothing was changed.',
			$this->refusal(fn () => $this->confirm($arguments, $this->rig->preview->preview($arguments, 'alice'))));
		$this->assertCount($rows, $this->app->rowIds(1));
	}

	/** @return void without the right to read the whole table the total is never taken as zero: the single tool is offered */
	public function testAListNeedsTheTotalOfTheTable(): void {
		$rig = CreateRowsRig::of($this, $this->app, 'bob');
		$arguments = ['view_id' => 41, 'rows' => [['cells' => [['column_id' => 11, 'value' => 'From bob']]]]];
		$this->assertSame(RowBatchMessages::totalUnreadable(), $this->refusal(fn () => $rig->preview->preview($arguments, 'bob')));
		$this->assertStringContainsString('tables_create_row', RowBatchMessages::totalUnreadable());
		$this->assertSame([], $this->app->callsOf('RowService', 'getRowsCount'));
	}

	/** @return void a zero that comes from a failed count is refused, in the plan and when confirmed; an empty table is not */
	public function testAFailedCountIsNeverAnEmptyTable(): void {
		$arguments = $this->rows([1]);
		$this->app->withoutRow(1, 5)->withoutRow(1, 6);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->assertSame(0, $plan['rowsInTable']);
		$this->app->withRow(1, 5, [11 => 'Alpha']);
		$this->app->countFails = true;
		$this->assertSame(RowBatchMessages::totalUnconfirmed(), $this->refusal(fn () => $this->rig->preview->preview($arguments, 'alice')));
		$this->assertSame(RowBatchMessages::totalUnconfirmed(), $this->refusal(fn () => $this->confirm($arguments, $plan)));
		$this->app->rowsFail = new \RuntimeException('database gone');
		$this->assertSame(TablesMessages::failed(), $this->refusal(fn () => $this->confirm($arguments, $plan)));
		$this->assertSame([], $this->app->callsOf('RowService', 'create'));
	}

	/** @return void who may add rows through a view but not read its table learns nothing about the values the table has */
	public function testAUniqueValueIsNeverDisclosedWithoutTheRightToReadTheTable(): void {
		$this->app->withView(42, 1, [11, 23])->withRow(1, 7, [11 => 'Old', 23 => 'A-1'])->grant('bob', 'view', 42, 'create');
		$rig = CreateRowsRig::of($this, $this->app, 'bob');
		foreach (['A-1', 'free'] as $code) {
			$arguments = ['view_id' => 42, 'rows' => [['cells' => [['column_id' => 11, 'value' => 'New'], ['column_id' => 23, 'value' => $code]]]]];
			$this->assertSame(RowBatchMessages::totalUnreadable(), $this->refusal(fn () => $rig->preview->preview($arguments, 'bob')));
			$this->assertSame(RowBatchMessages::totalUnreadable(), $this->refusal(fn () => $rig->handler->handle($arguments + ['confirm' => true, 'plan_state' => 'x'], 'bob')));
		}
		$this->assertSame([], $this->app->callsOf('ColumnBusiness', 'validateValue'));
		$this->assertSame([], $this->app->callsOf('RowService', 'getRowsCount'));
	}

	/** @return void the right to read the table, lost between two rows, ends the list before the next value is looked up */
	public function testTheRightToReadIsAskedAgainForEveryRow(): void {
		$this->app->withView(42, 1, [11, 23])->withRow(1, 7, [11 => 'Old', 23 => 'A-1'])->grant('bob', 'view', 42, 'create')->grant('bob', 'table', 1, 'read');
		$rig = CreateRowsRig::of($this, $this->app, 'bob');
		$arguments = ['view_id' => 42, 'confirm_shared' => true, 'rows' => array_map(static fn (string $code): array =>
			['cells' => [['column_id' => 11, 'value' => 'New'], ['column_id' => 23, 'value' => $code]]], ['B-1', 'C-1'])];
		$plan = $rig->preview->preview($arguments, 'bob');
		$this->app->afterCreate = function (): void {
			$this->app->revoke('bob', 'table', 1)->withRow(1, 8, [23 => 'C-1']);
		};
		$receipt = $this->answer($rig->handler->handle($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'bob'));
		$this->assertSame([1, 0, 1, RowBatchMessages::accessChanged()],
			[$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['not_attempted'], $receipt['stopped']]);
		$this->assertArrayNotHasKey('target', $receipt);
	}

	/** @return void the MCP grant and scope are asked before every row; lost or unreadable, they end the list with its receipt */
	public function testAGrantRevokedBetweenTwoRowsStopsTheList(): void {
		foreach ([[false, RowBatchMessages::accessChanged()], [new PolicyUnavailable('private detail'), RowBatchMessages::policyUnavailable()]] as [$answer, $reason]) {
			$this->setUp();
			$arguments = $this->rows([1, 2, 3]);
			$plan = $this->rig->preview->preview($arguments, 'alice');
			$this->app->afterCreate = function () use ($answer): void {
				$this->rig->admits = $answer;
			};
			$receipt = $this->confirm($arguments, $plan);
			$this->assertSame([1, 0, 2, $reason], [$receipt['batch']['applied'], $receipt['batch']['failed'], $receipt['batch']['not_attempted'], $receipt['stopped']]);
			$this->assertSame(array_fill(0, 2, ['alice', 'tables', 'create', ['1']]), $this->rig->asked);
			$this->assertArrayNotHasKey('target', $receipt);
			$this->assertCount(1, $this->app->callsOf('RowService', 'create'));
		}
		$this->setUp();
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->rig->admits = false;
		$this->assertSame(RowBatchMessages::accessChanged(), $this->refusal(fn () => $this->confirm($arguments, $plan)));
		$this->assertSame([], $this->app->callsOf('RowService', 'create'));
	}

	/** @return void a missing table and one the user may not write are refused alike, without naming a row */
	public function testATargetRefusalNamesNoRow(): void {
		foreach ([['alice', 404], ['alice', 2], ['dave', 1]] as [$user, $table]) {
			$arguments = ['table_id' => $table] + $this->rows([1]);
			$this->assertSame(TablesMessages::notFound(), $this->refusal(fn () => CreateRowsRig::of($this, $this->app, $user)->preview->preview($arguments, $user)));
		}
	}

	/** @return void the table of somebody else needs one shared confirmation for the whole list */
	public function testASharedTableIsConfirmedOnce(): void {
		$rig = CreateRowsRig::of($this, $this->app, 'carol');
		$arguments = $this->rows([1, 2]);
		$plan = $rig->preview->preview($arguments, 'carol');
		$this->assertTrue($plan['shared']);
		$confirmed = $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		$answer = json_decode($rig->handler->handle($confirmed, 'carol')['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame([true, 'shared'], [$answer['requiresConfirmation'], $answer['scope']]);
		$this->assertSame([], $this->app->callsOf('RowService', 'create'));
		$this->assertSame(2, $this->answer($rig->handler->handle($confirmed + ['confirm_shared' => true], 'carol'))['batch']['applied']);
	}

	/** @return void through a view the plan warns that a row may not appear, and no hidden column is shown */
	public function testAViewWarnsAndHidesItsHiddenColumns(): void {
		$arguments = ['view_id' => 41, 'rows' => [['cells' => [['column_id' => 11, 'value' => 'In view']]]]];
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$receipt = $this->confirm($arguments, $plan);
		$this->assertContains(RowWriteMessages::viewCreateNote(), $plan['notes']);
		$this->assertSame('ok', $this->app->row(1, $receipt['applied'][0]['rowId'])['data'][14]);
		$this->assertStringNotContainsString('Secret', (string)json_encode([$plan, $receipt]));
	}

	/** @return void a value Tables kept differently is reported for its row and on the card */
	public function testAValueKeptDifferentlyIsReported(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->app->tamper = static fn (array $values): array => $values[11] === 'Row 2' ? [11 => 'Row'] + $values : $values;
		$receipt = $this->confirm($arguments, $plan);
		$this->assertArrayNotHasKey('cells', $receipt['applied'][0]);
		$this->assertSame(['columnId' => 11, 'requested' => 'Row 2', 'returned' => 'Row'], $receipt['applied'][1]['cells'][0]);
		$this->assertContains(RowWriteMessages::differs(), $receipt['notes']);
		$this->assertSame(['stored_differs', 2], [$receipt['outcome'], $receipt['batch']['applied']]);
		$text = json_encode($receipt, JSON_THROW_ON_ERROR);
		$module = TablesHandlers::module($this, TablesScene::app());
		$card = WriteCardResult::receipt(['content' => [['type' => 'text', 'text' => $text]]], self::TOOL, false, $module);
		$this->assertContains(['kind' => 'field', 'label' => 'Note', 'text' => RowWriteMessages::differs()], $card['structuredContent'][PlanCard::KEY]['rows']);
		$this->assertSame([], $module->renderReceiptFields(['notes' => ['single']]));
	}

	/** @return void the card holds one line per row; a value too long for it sends the answer to the chat */
	public function testTheCardShowsEveryRowOrSendsTheAnswerToTheChat(): void {
		$this->app->withColumn(['id' => 22, 'tableId' => 1, 'title' => "No\u{202E}tes"]);
		$module = TablesHandlers::module($this, TablesScene::app());
		foreach ([['*short*', false], [str_repeat('x', 1150), false], [str_repeat('x', 1300), true]] as [$value, $chat]) {
			$arguments = $this->rows([1]);
			$arguments['rows'][] = ['cells' => [['column_id' => 11, 'value' => 'T'], ['column_id' => 22, 'value' => $value]]];
			$plan = $this->rig->preview->preview($arguments, 'alice');
			$result = PlanRenderer::result($module, self::TOOL, $plan, true, false);
			$this->assertSame($chat, $result['structuredContent'][PlanCard::KEY]['replyInChat'] ?? false, (string)strlen($value));
			$this->assertStringNotContainsString("\u{202E}", $result['content'][0]['text']);
		}
	}

	/** @return void a column name the card cuts asks for the answer in the chat, which has it whole */
	public function testALongColumnNameGoesToTheChat(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		foreach ([[200, false], [201, true]] as [$length, $chat]) {
			$title = str_repeat('n', $length - 3) . 'END';
			$this->app->withColumn(['id' => 22, 'tableId' => 1, 'title' => $title]);
			$arguments = $this->rows([1]);
			$arguments['rows'][] = ['cells' => [['column_id' => 11, 'value' => 'T'], ['column_id' => 22, 'value' => 'v']]];
			$result = PlanRenderer::result($module, self::TOOL, $this->rig->preview->preview($arguments, 'alice'), true, false);
			$this->assertSame($chat, $result['structuredContent'][PlanCard::KEY]['replyInChat'] ?? false, (string)$length);
			$this->assertStringContainsString("**$title** v", $result['content'][0]['text']);
		}
	}

	/** @return void the text of the chat has every value whole, however long; only the card cuts, and then asks for the answer in the chat */
	public function testTheTextOfTheChatHasEveryValueWhole(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		$long = str_repeat('0123456789', 900) . 'END-OF-TEXT';
		$arguments = $this->rows([1]);
		$arguments['rows'][] = ['cells' => [['column_id' => 11, 'value' => 'T'], ['column_id' => 22, 'value' => $long]]];
		$plan = $this->rig->preview->preview($arguments, 'alice');
		foreach ([[false, false], [true, false], [true, true]] as [$apps, $compact]) {
			$result = PlanRenderer::result($module, self::TOOL, $plan, $apps, $compact);
			$this->assertStringContainsString('**Notes** ' . $long, $result['content'][0]['text']);
			$card = $result['structuredContent'][PlanCard::KEY] ?? null;
			$this->assertSame($apps, $card !== null);
			$this->assertStringNotContainsString('END-OF-TEXT', (string)json_encode($card));
			$this->assertSame($apps, $card['replyInChat'] ?? false);
		}
	}

	/** @return void the chat shows spaces, tabs, line breaks and hidden characters exactly; a card that flattens them asks for the answer in the chat */
	public function testAValueThatOneLineCannotShowIsExactInTheChat(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		$values = ['BEGIN' . str_repeat(' ', 1200) . 'END-OF-TEXT', "linha  1\nlinha\t2", " outer", "a\u{202E}b\u{202E}c END", "a\u{A0}b", "a\r\nb"];
		foreach ([...$values, 'plain *value*', '"linha\\u0020\\u00201\\nlinha\\t2"'] as $index => $value) {
			$arguments = $this->rows([1]);
			$arguments['rows'][] = ['cells' => [['column_id' => 11, 'value' => 'T'], ['column_id' => 22, 'value' => $value]]];
			$result = PlanRenderer::result($module, self::TOOL, $this->rig->preview->preview($arguments, 'alice'), true, false);
			$this->assertSame(1, preg_match('/^- 2: .*\*\*Notes\*\* (.*)$/mu', $result['content'][0]['text'], $match));
			$shown = preg_replace('/\\\\([^\w\s])/u', '$1', $match[1]);
			$this->assertSame($value, str_starts_with($shown, '"') ? json_decode($shown, flags: JSON_THROW_ON_ERROR) : $shown);
			$this->assertDoesNotMatchRegularExpression('/ {2,}|[\t\x{202E}\x{A0}]/u', $match[1]);
			$card = $result['structuredContent'][PlanCard::KEY];
			$this->assertSame([isset($values[$index]), isset($values[$index])], [$card['replyInChat'] ?? false, $card['truncated']], $value);
			$this->assertStringNotContainsString(PlanText::INEXACT, implode('', array_column($card['rows'], 'text')));
		}
	}

	/** @return void an unexpected failure is logged by class and code only, and what was done stays in the receipt */
	public function testAnUnexpectedFailureKeepsItsMessageToTheLog(): void {
		$arguments = $this->rows([1, 2]);
		$plan = $this->rig->preview->preview($arguments, 'alice');
		$this->app->afterCreate = function (): void {
			$this->app->broken = new \RuntimeException('private detail', 7);
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([1, 1], [$receipt['batch']['applied'], $receipt['batch']['not_attempted']]);
		$this->assertStringNotContainsString('private detail', (string)json_encode([$receipt, $this->rig->logged]));
		$this->assertSame([], $this->rig->held);
	}

	/** @param list<int> $numbers one row per number @return array{table_id:int, rows:list<array<string, mixed>>} arguments on table 1 */
	private function rows(array $numbers): array {
		return ['table_id' => 1, 'rows' => array_map(static fn (int $n): array =>
			['cells' => [['column_id' => 11, 'value' => 'Row ' . $n], ['column_id' => 12, 'value' => $n]]], $numbers)];
	}

	/** @return void the owner changes the limit of a column the rows use */
	private function raiseLimit(): void {
		$this->app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => 2000]);
	}

	/** @param array<string, mixed> $arguments rows @param array<string, mixed> $plan its plan @return array<string, mixed> the receipt */
	private function confirm(array $arguments, array $plan): array {
		return $this->answer($this->rig->handler->handle($arguments + ['confirm' => true, PlanState::ARGUMENT => $plan['plan_state']], 'alice'));
	}

	/** @param array<string, mixed> $result MCP result @return array<string, mixed> its receipt, the same in the text and the structured content */
	private function answer(array $result): array {
		$this->assertEquals($result['structuredContent'], json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
		return $result['structuredContent'];
	}

	/** @param array<string, mixed> $arguments rows @param array<string, mixed> $plan old plan @return array<string, mixed> the plan that replaces it */
	private function changed(array $arguments, array $plan): array {
		$writes = count($this->app->callsOf('RowService', 'create'));
		try {
			$this->confirm($arguments, $plan);
		} catch (PlanChanged $changed) {
			$this->assertCount($writes, $this->app->callsOf('RowService', 'create'));
			$this->assertSame([], $this->rig->held);
			return $changed->plan;
		}
		$this->fail('A changed state was accepted');
	}

	/** @param \Closure(): mixed $call refused call @return string its message */
	private function refusal(\Closure $call): string {
		try {
			$call();
		} catch (ToolFailure $refusal) {
			return $refusal->getMessage();
		}
		$this->fail('The call was accepted');
	}
}
