<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
use OCA\Mcp\Modules\Tables\Reading\{ColumnLookup, ListRelationTargetsHandler, RelationTargets, TablesDiscovery, ViewsDiscovery};
use OCA\Mcp\Modules\Tables\Writing\RelationWriteGate;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{FakeTablesRowsApp, RowsScene};
use PHPUnit\Framework\TestCase;

/** Targets a relation column can take: only what the account reads, each with the columns that can name a row. */
final class RelationTargetsTest extends TestCase {
	/** @return void The owner sees the table and its view; the hidden column of the view is no label there. */
	public function testReadableTablesAndViewsWithTheirLabels(): void {
		$answer = $this->answer(RowsScene::app(), 'alice');
		$this->assertSame([2, false, null, TablesMessages::UNTRUSTED_NOTICE], [$answer['total'], $answer['hasMore'], $answer['nextOffset'], $answer['notice']]);
		[$table, $view] = $answer['targets'];
		$this->assertSame(['table', 1, 1, 'Events', true], [$table['type'], $table['id'], $table['tableId'], $table['title'], $table['usable']]);
		$this->assertSame([['id' => 11, 'title' => 'Item', 'type' => 'text'], ['id' => 12, 'title' => 'Amount', 'type' => 'number'], ['id' => 14, 'title' => 'Secret note', 'type' => 'text']], $table['labelColumns']);
		$this->assertSame(['view', 31, 1, 'Open events', true, [11, 12]], [$view['type'], $view['id'], $view['tableId'], $view['title'], $view['usable'], array_column($view['labelColumns'], 'id')]);
	}

	/** @return void Nobody learns of a table or view whose rows they cannot read. */
	public function testOnlyWhatTheAccountReads(): void {
		$seen = function (string $uid): array {
			return array_map(static fn (array $t): string => $t['type'] . ' ' . $t['id'], $this->answer(RowsScene::app(), $uid)['targets']);
		};
		$this->assertSame(['table 2', 'view 31'], $seen('bob'));
		$this->assertSame('table 1', $seen('carol')[0]);
		$this->assertNotContains('table 1', $seen('gina'), 'creating rows is not reading them');
		$this->assertSame([], $seen('dave'));
	}

	/** @return void A target without a possible label, or with a saved rule that Tables would not apply, stays listed as unusable. */
	public function testUnusableTargetsAreMarked(): void {
		$app = RowsScene::app()->withTable(3, 'alice', "Kinds\u{202E}")->withColumn(['id' => 32, 'tableId' => 3, 'title' => 'Kind', 'type' => 'selection', 'subtype' => ''])
			->withViewRules(31, '[[{"columnId":21,"operator":"contains","value":"x"}]]', null);
		$targets = $this->answer($app, 'alice')['targets'];
		$this->assertSame([[1, true], [3, false], [31, false]], array_map(static fn (array $t): array => [$t['id'], $t['usable']], $targets));
		$this->assertSame(["Kinds\u{FFFD}", [], []], [$targets[1]['title'], $targets[1]['labelColumns'], $targets[2]['labelColumns']]);
	}

	/** @return void Pages follow one another without repeating a target. */
	public function testPages(): void {
		$first = $this->answer(RowsScene::app(), 'alice', ['limit' => 1]);
		$this->assertSame([1, 2, true, 1], [count($first['targets']), $first['total'], $first['hasMore'], $first['nextOffset']]);
		$second = $this->answer(RowsScene::app(), 'alice', ['limit' => 1, 'offset' => 1]);
		$this->assertSame([31, false], [$second['targets'][0]['id'], $second['hasMore']]);
	}

	/** @param FakeTablesRowsApp $app Native state. @param string $uid Account. @param array<string,int> $page Page. @return array<string,mixed> Decoded answer. */
	private function answer(FakeTablesRowsApp $app, string $uid, array $page = []): array {
		$targets = new RelationTargets(new TablesDiscovery($app), new ViewsDiscovery($app), new ColumnLookup($app), new RelationWriteGate($app), $app);
		return json_decode((new ListRelationTargetsHandler($targets))->handle($page, $uid)['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
