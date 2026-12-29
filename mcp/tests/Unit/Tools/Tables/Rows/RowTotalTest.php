<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Rows;

use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Presentation\RowsMessages;
use OCA\Mcp\Modules\Tables\Reading\RowsRequest;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{DeletionRig, RowsScene, TablesRowsWiring, WriteScene};
use PHPUnit\Framework\TestCase;

/** The total of tables_list_rows: the whole table or view, never a zero that is not known. */
final class RowTotalTest extends TestCase {
	/** @return void the filter of the call does not change the total; the saved filter of a view does */
	public function testItCountsTheTableOrViewWhateverTheCallFilters(): void {
		$rig = DeletionRig::of($this, WriteScene::app());
		$filter = ['filter' => [[['column_id' => 11, 'operator' => 'is-equal', 'value' => 'Nothing']]]];
		$this->assertSame(['total' => 2], $rig->total->of(RowsRequest::of(['table_id' => 1] + $filter), 'alice'));
		$this->assertSame(['total' => 1], $rig->total->of(RowsRequest::of(['view_id' => 41] + $filter), 'alice'));
	}

	/** @return void Tables answers 0 when its count failed, so 0 is told only when a read finds no row either */
	public function testAFailedCountIsNotZero(): void {
		$app = WriteScene::app()->withTable(9, 'alice')->withColumn(['id' => 91, 'tableId' => 9])->withTable(10, 'alice');
		$rig = DeletionRig::of($this, $app);
		$unknown = ['total' => null, 'totalUnknown' => RowsMessages::totalUnconfirmed()];
		$this->assertSame(['total' => 0], $rig->total->of(RowsRequest::of(['table_id' => 9]), 'alice'));
		$this->assertSame($unknown, $rig->total->of(RowsRequest::of(['table_id' => 10]), 'alice'), 'no column to read rows by');
		$app->countFails = true;
		$this->assertSame($unknown, $rig->total->of(RowsRequest::of(['table_id' => 1]), 'alice'));
		$this->assertSame($unknown, $rig->total->of(RowsRequest::of(['view_id' => 41]), 'alice'));
		$app->rowsFail = new \RuntimeException('database gone');
		$this->assertSame($unknown, $rig->total->of(RowsRequest::of(['table_id' => 9]), 'alice'));
	}

	/** @return void without the right to count the answer says so; another session never counts */
	public function testWithoutTheRightToCountTheAnswerSaysSo(): void {
		$app = WriteScene::app();
		$app->countDenied = true;
		$this->assertSame(['total' => null, 'totalUnknown' => RowsMessages::totalDenied()], DeletionRig::of($this, $app)->total->of(RowsRequest::of(['table_id' => 1]), 'alice'));
		$other = DeletionRig::of($this, WriteScene::app(), 'bob');
		$this->assertNull($other->total->of(RowsRequest::of(['table_id' => 1]), 'alice')['total']);
	}

	/** @return void who sees no column of the target is not told how many rows it has, and nothing is counted */
	public function testWithoutAVisibleColumnThereIsNoTotal(): void {
		$app = WriteScene::app()->withTable(10, 'alice')->withRow(10, 1, [])->withRow(10, 2, [])->withView(45, 1, []);
		$unknown = ['total' => null, 'totalUnknown' => RowsMessages::totalUnconfirmed()];
		foreach ([['table_id' => 10], ['view_id' => 45]] as $target) {
			$this->assertSame($unknown, DeletionRig::of($this, $app)->total->of(RowsRequest::of($target), 'alice'));
		}
		$this->assertSame([[], []], [$app->callsOf('RowService', 'getRowsCount'), $app->callsOf('RowService', 'getViewRowsCount')]);
	}

	/** @return void a Tables version whose counts were not proven, or with another signature, is not asked */
	public function testAVersionWithoutEvidenceIsNotCounted(): void {
		$app = WriteScene::app('2.6.0');
		$this->assertSame(['total' => null, 'totalUnknown' => RowsMessages::totalUnconfirmed()], DeletionRig::of($this, $app)->total->of(RowsRequest::of(['table_id' => 1]), 'alice'));
		$this->assertSame([], $app->callsOf('RowService', 'getRowsCount'));
		$this->assertTrue(TablesRowsWiring::capabilities('2.5.0')->countsRows());
		foreach (TablesWriteCapabilities::TOTAL_MEMBERS as $missing) {
			$this->assertFalse(TablesRowsWiring::capabilities('2.5.0', static fn (array $entry): bool => $entry !== $missing)->countsRows(), $missing[1]);
		}
	}

	/** @return void a call that does not ask gets the answer it always got and counts nothing */
	public function testACallThatDoesNotAskIsUnchanged(): void {
		$app = RowsScene::app();
		$handler = TablesRowsWiring::handler($this, $app, 'bob');
		$answer = static fn (array $more): array => json_decode($handler->handle(['view_id' => 31, 'limit' => 2] + $more, 'bob')['content'][0]['text'], true);
		$plain = $answer([]);
		require_once __DIR__ . '/../../../../Integration/Compat/LegacyCatalogContract.php';
		$this->assertSame(LegacyCatalogContract::TABLES_LIST_ROWS_1_8_0, array_slice(array_keys(RowsRequest::schema()), -1));
		$this->assertArrayNotHasKey('total', $plain);
		$this->assertSame([], $app->callsOf('RowService', 'getViewRowsCount'));
		$this->assertSame($plain, $answer(['include_total' => false]));
		$asked = $answer(['include_total' => true]);
		$this->assertGreaterThan(2, $asked['total']);
		$this->assertSame($plain, array_diff_key($asked, ['total' => 1]));
	}
}
