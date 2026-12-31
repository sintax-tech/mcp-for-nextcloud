<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Handler;

use OCA\Mcp\Tests\Unit\Tools\Tables\Support\RowsScene;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesRowsWiring;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesScene;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Tables\Presentation\RowsMessages;
use OCA\Mcp\Modules\Tables\Tools\ListRows;
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
use PHPUnit\Framework\TestCase;

/** tables_list_rows: the target with its link, the rows with authorship and visible cells, paging, and invalid calls. */
final class ListRowsHandlerTest extends TestCase {
	/**
	 * Bob's first page through the view.
	 *
	 * @return void
	 */
	public function testTheAnswer(): void {
		$answer = json_decode(TablesRowsWiring::handler($this, RowsScene::app(), 'bob')->handle(['view_id' => 31, 'limit' => 2], 'bob')['content'][0]['text'], true);
		$this->assertSame(['viewId', 'url', 'rows', 'hasMore', 'nextCursor', 'offsetLimitReached', 'truncatedCells', 'notice'], array_keys($answer));
		$this->assertSame(TablesScene::BASE . '#/view/31', $answer['url']);
		$this->assertSame(TablesMessages::UNTRUSTED_NOTICE, $answer['notice']);
		$this->assertSame(['id', 'createdBy', 'createdAt', 'lastEditBy', 'lastEditAt', 'cells'], array_keys($answer['rows'][0]));
		$this->assertSame(['columnId' => 11, 'value' => 'Alpha'], $answer['rows'][0]['cells'][0]);
		$this->assertTrue($answer['hasMore']);
		$this->assertStringStartsWith('v1.', $answer['nextCursor']);
	}

	/** The documented JSON passes the published schema and selects only row 42. */
	public function testGuideExampleReopensOneRow(): void {
		self::assertSame(1, preg_match('/`(\{[^`]+\})`/', RowsMessages::GUIDE_NOTE, $example));
		$args = json_decode($example[1], true, flags: JSON_THROW_ON_ERROR);
		$app = RowsScene::app()->withTable(7, 'alice', 'Guide')
			->withColumn(['id' => 71, 'tableId' => 7, 'title' => 'Item', 'type' => 'text', 'subtype' => 'line'])
			->withRow(7, 41, [71 => 'Wanted more'])
			->withRow(7, 42, [71 => 'Wanted'])
			->withView(31, 7, 'Guide view', [71])
			->withViewRules(31, '[[{"columnId":71,"operator":"contains","value":"Wanted"}]]', null);
		$idCondition = ['columnId' => -1, 'operator' => 'is-equal', 'value' => '42'];
		$savedCondition = ['columnId' => 71, 'operator' => 'contains', 'value' => 'Wanted'];
		$viewArgs = ['view_id' => 31, 'filter' => $args['filter']];
		$handler = TablesRowsWiring::handler($this, $app, 'alice');
		foreach ([$args, $viewArgs] as $call) {
			$validated = ArgumentValidator::validate(ListRows::definition()->inputSchema, $call);
			$result = $handler->handle($validated, 'alice');
			$answer = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame([42], array_column($answer['rows'], 'id'));
			self::assertFalse($answer['hasMore']);
		}
		$calls = $app->callsOf('Row2Mapper', 'findAll');
		self::assertSame([[$idCondition]], $calls[0][4]);
		self::assertSame([[$savedCondition, $idCondition]], $calls[1][4]);
	}

	/**
	 * Both or neither target, an empty filter, an empty group, a repeated sort column and a search starting with @ are
	 * invalid calls.
	 *
	 * @return void
	 */
	public function testInvalidCalls(): void {
		foreach ([[], ['table_id' => 1, 'view_id' => 31], ['view_id' => 31, 'filter' => []], ['view_id' => 31, 'filter' => [[]]],
			['view_id' => 31, 'sort' => [['column_id' => 12, 'mode' => 'ASC'], ['column_id' => 12, 'mode' => 'DESC']]], ['view_id' => 31, 'search' => '@me']] as $args) {
			try {
				TablesRowsWiring::handler($this, RowsScene::app(), 'bob')->handle($args, 'bob');
				$this->fail('accepted ' . json_encode($args));
			} catch (ArgumentValidationException | \OCA\Mcp\Mcp\Tools\Results\ToolFailure) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
