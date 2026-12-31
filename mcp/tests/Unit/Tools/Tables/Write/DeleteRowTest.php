<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicy, PlanCard, PlanChanged, PlanRenderer};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, RowWriteMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Tools\{DeleteRow, DeleteView};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{DeletionRig, FakeTablesWriteApp, TablesHandlers, TablesScene, WriteScene};
use PHPUnit\Framework\TestCase;

/** tables_delete_row: what the plan shows, who may delete, that nothing changed since, and what is said when Tables fails. */
final class DeleteRowTest extends TestCase {
	private FakeTablesWriteApp $app;

	/** @return void the write scene */
	protected function setUp(): void {
		$this->app = WriteScene::app();
	}

	/** @return void the tool needs the delete grant and its capability, and never skips its confirmation */
	public function testTheToolUsesTheDeleteGrantAndAlwaysConfirms(): void {
		$definition = DeleteRow::definition();
		$this->assertSame(['tables', 'delete', ['tables.native_deletion_api']], [$definition->module, $definition->operation, $definition->requires]);
		require_once __DIR__ . '/../../../../Integration/Compat/LegacyCatalogContract.php';
		$this->assertSame([$definition->name => 'delete', DeleteView::definition()->name => 'delete'], LegacyCatalogContract::TABLES_DELETE_TOOLS_1_8_0);
		$this->assertStringNotContainsString($definition->name, (string)json_encode(ConfirmationPolicy::OPERATIONS));
	}

	/** @return void the owner sees the row, confirms once and only that row goes */
	public function testTheOwnerDeletesOneRow(): void {
		$rig = DeletionRig::of($this, $this->app);
		$arguments = ['table_id' => 1, 'row_id' => 5];
		$plan = $rig->rowPreview->preview($arguments, 'alice');
		$this->assertSame([], $this->app->callsOf('RowService', 'delete'), 'the plan deletes nothing');
		$this->assertSame(['tableId' => 1, 'url' => TablesScene::BASE . '#/table/1', 'rowId' => 5, 'title' => 'Table 1'], $plan['target']);
		$this->assertSame(['columnId' => 11, 'column' => 'Title', 'value' => 'Alpha'], $plan['values'][0]);
		$this->assertSame([false, [], false], [$plan['recoverable'], $plan['usedBy'], isset($plan['shared'])]);
		$this->assertSame([DeletionMessages::wholeRow(), DeletionMessages::usesVisibleOnly()], $plan['notes']);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_row', $plan);
		foreach (['**Title** Alpha', '**Amount** 10', 'table 1, row 5', DeletionMessages::rowPlan(), DeletionMessages::usesVisibleOnly()] as $shown) {
			$this->assertStringContainsString($shown, $text);
		}

		$receipt = self::json($rig->row->handle($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
		$this->assertSame(['deleted', $plan['target'], false], [$receipt['status'], $receipt['target'], $receipt['recoverable']]);
		$this->assertArrayNotHasKey('notes', $receipt);
		$this->assertSame([6], $this->app->rowIds(1));
		$this->assertSame([[5, null, 'alice', 1]], $this->app->callsOf('RowService', 'delete'));
	}

	/** @return void through a view: only its columns are shown, and a row outside its filter reads like one that does not exist */
	public function testThroughAViewARowOutsideItReadsAsMissing(): void {
		$this->app->grant('erin', 'view', 41, 'delete');
		$rig = DeletionRig::of($this, $this->app, 'erin');
		$plan = $rig->rowPreview->preview(['view_id' => 41, 'row_id' => 5], 'erin');
		$this->assertSame([11, 12, 13, 15, 16, 21, 22], array_column($plan['values'], 'columnId'));
		$this->assertStringNotContainsString('Secret', (string)json_encode($plan));
		$outside = $this->refusal(fn () => $rig->rowPreview->preview(['view_id' => 41, 'row_id' => 6], 'erin'));
		$missing = $this->refusal(fn () => $rig->rowPreview->preview(['view_id' => 41, 'row_id' => 404], 'erin'));
		$this->assertSame($missing, $outside);
		$rig->row->handle(['view_id' => 41, 'row_id' => 5, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'erin');
		$this->assertSame([[5, 41, 'erin', null]], $this->app->callsOf('RowService', 'delete'));
		$this->assertSame([6], $this->app->rowIds(1));
	}

	/** @return void who reads but may not delete is told so; who cannot read learns nothing */
	public function testThePermissionToDeleteIsNative(): void {
		$carol = DeletionRig::of($this, $this->app, 'carol');
		$this->assertSame(CommonMessages::forbidden(), $this->refusal(fn () => $carol->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'carol')));
		$dave = DeletionRig::of($this, $this->app, 'dave');
		$this->assertSame(TablesMessages::notFound(), $this->refusal(fn () => $dave->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'dave')));
		$this->app->grant('carol', 'table', 1, 'delete');
		$arguments = ['table_id' => 1, 'row_id' => 5];
		$plan = $carol->rowPreview->preview($arguments, 'carol');
		$this->app->revoke('carol', 'table', 1)->grant('carol', 'table', 1, 'read');
		$this->assertSame(CommonMessages::forbidden(), $this->refusal(fn () => $carol->row->handle($arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'carol')));
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void in a table of somebody else the plan says so and the deletion waits for the shared confirmation */
	public function testATableOfSomebodyElseNeedsTheSharedConfirmation(): void {
		$this->app->grant('carol', 'table', 1, 'delete');
		$rig = DeletionRig::of($this, $this->app, 'carol');
		$arguments = ['table_id' => 1, 'row_id' => 5];
		$plan = $rig->rowPreview->preview($arguments, 'carol');
		$this->assertTrue($plan['shared']);
		$this->assertContains(RowWriteMessages::shared(), $plan['notes']);
		$confirmed = $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		$answer = self::json($rig->row->handle($confirmed, 'carol'));
		$this->assertSame([true, 'shared'], [$answer['requiresConfirmation'], $answer['scope']]);
		$this->assertSame([5, 6], $this->app->rowIds(1));
		$this->assertSame('deleted', self::json($rig->row->handle($confirmed + ['confirm_shared' => true], 'carol'))['status']);
	}

	/** @return void an own table that others have, whole or through a view, waits for the shared confirmation as well */
	public function testAnOwnSharedTableNeedsTheSharedConfirmation(): void {
		foreach ([['table', 1, 'user', 'bob'], ['table', 1, 'group', 'staff'], ['view', 41, 'user', 'bob'], ['view', 41, 'link', 'secret-token']] as [$type, $id, $kind, $receiver]) {
			$this->setUp();
			$this->app->sharing($type, $id, $kind, $receiver, 'read');
			$rig = DeletionRig::of($this, $this->app);
			$arguments = ['table_id' => 1, 'row_id' => 5];
			$plan = $rig->rowPreview->preview($arguments, 'alice');
			$this->assertTrue($plan['shared'], "$type $kind");
			$this->assertContains(DeletionMessages::shared(true), $plan['notes']);
			$confirmed = $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']];
			$answer = self::json($rig->row->handle($confirmed, 'alice'));
			$this->assertSame([true, 'shared', DeletionMessages::shared(true)], [$answer['requiresConfirmation'], $answer['scope'], $answer['message']]);
			$this->assertSame([], $this->app->callsOf('RowService', 'delete'));
			$this->assertSame('deleted', self::json($rig->row->handle($confirmed + ['confirm_shared' => true], 'alice'))['status']);
		}
	}

	/** @return void an application that shows the own table or one of its views asks too, whoever made it, without naming it */
	public function testAnApplicationWithTheTableNeedsTheSharedConfirmation(): void {
		foreach ([[[41], []], [[], [1]]] as [$views, $tables]) {
			$this->setUp();
			$this->app->withApplication(9, 'Private', ['bob'], $views, $tables);
			$rig = DeletionRig::of($this, $this->app);
			$plan = $rig->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
			$this->assertTrue($plan['shared'] ?? false);
			$this->assertStringNotContainsString('Private', (string)json_encode($plan));
			$answer = self::json($rig->row->handle(['table_id' => 1, 'row_id' => 5, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
			$this->assertSame('shared', $answer['scope']);
			$this->assertSame([], $this->app->callsOf('RowService', 'delete'));
		}
		$this->setUp();
		// Node 1 as a view and node 41 as a table are other objects.
		$this->app->withApplication(9, 'Other', ['bob'], [1], [41]);
		$this->assertArrayNotHasKey('shared', DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice'));
	}

	/** @return void however many applications the server has, only the places of the table and its views are read */
	public function testOnlyTheApplicationsOfTheTableAreRead(): void {
		for ($id = 100; $id < 400; $id++) {
			$this->app->withApplication($id, "Other $id", ['alice', 'bob'], [$id], [$id]);
		}
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$this->assertArrayNotHasKey('shared', $plan);
		$this->assertSame([[1, 0], [41, 1]], $this->app->callsOf('ContextNodeRelationMapper', 'getRelIdsForNode'));
	}

	/** @return void shares or applications that cannot be read never refuse the row: the plan asks the shared confirmation and says why */
	public function testAnUnknownAudienceCountsAsShared(): void {
		foreach (['shares', 'applications'] as $unknown) {
			$this->setUp();
			$this->app->unknownAudience = $unknown;
			$rig = DeletionRig::of($this, $this->app);
			$plan = $rig->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
			$this->assertTrue($plan['shared']);
			$this->assertContains(DeletionMessages::audienceIncomplete(), $plan['notes']);
			$confirmed = ['table_id' => 1, 'row_id' => 5, 'confirm' => true, 'plan_state' => $plan['plan_state']];
			$this->assertSame('shared', self::json($rig->row->handle($confirmed, 'alice'))['scope']);
			$this->assertSame('deleted', self::json($rig->row->handle($confirmed + ['confirm_shared' => true], 'alice'))['status']);
		}
	}

	/** @return void a sibling view that relates to a table outside the scope neither blocks the row nor is described, and its share still counts */
	public function testASiblingViewOutsideTheScopeDoesNotBlockTheRow(): void {
		$this->app->withTable(2, 'alice')->withColumn(['id' => 71, 'tableId' => 2, 'title' => 'Label'])
			->withColumn(['id' => 25, 'tableId' => 1, 'title' => 'Outside', 'type' => 'relation', 'subtype' => '', 'customSettings' => ['relationType' => 'table', 'targetId' => 2, 'labelColumn' => 71]])
			->withView(49, 1, [11, 25], [], '[[{"columnId":25,"operator":"is-equal","value":"1"}]]');
		foreach ([false, true] as $shared) {
			if ($shared) {
				$this->app->sharing('view', 49, 'user', 'bob', 'read');
			}
			$rig = DeletionRig::of($this, $this->app, 'alice', ['1']);
			$plan = $rig->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
			$this->assertSame($shared, $plan['shared'] ?? false);
			$this->assertNotContains(DeletionMessages::audienceIncomplete(), $plan['notes']);
			$this->assertStringNotContainsString('View 49', (string)json_encode($plan));
		}
		$this->expectException(TableScopeRefusal::class);
		$rig->viewPreview->preview(['view_id' => 49], 'alice');
	}

	/** @return void permission to create on a table opens its columns, not its rows: the views the account reads are still asked */
	public function testPermissionToCreateDoesNotHideTheReadableViews(): void {
		$this->app->withTable(3, 'bob')->withColumn($this->relation(51, 3))->withRow(3, 9, [51 => 5])
			->withView(43, 3, [51])->grant('alice', 'view', 43, 'read');
		$used = fn (): array => array_map(static fn (array $use): array => [$use['type'], $use['id'], $use['rows']],
			DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice')['usedBy']);
		$this->assertSame([['view', 43, 1]], $used());
		$this->app->grant('alice', 'table', 3, 'create');
		$this->assertSame([['view', 43, 1]], $used(), 'create does not replace the view');
		$this->app->grant('alice', 'table', 3, 'read');
		$this->assertSame([['table', 3, 1]], $used(), 'the whole table does');
	}

	/** @return void a permission of the parent table that cannot be read does not stop the plan: the view is asked and the search is said to be incomplete */
	public function testAnUnknownPermissionOfTheParentKeepsThePlan(): void {
		$this->app->withTable(3, 'bob')->withColumn($this->relation(51, 3))->withRow(3, 9, [51 => 5])
			->withView(43, 3, [51])->withView(44, 3, [51])->grant('alice', 'view', 43, 'read')->grant('alice', 'view', 44, 'read');
		$this->app->unknownRowsOf = 3;
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$this->assertSame([['view', 43], ['view', 44]], array_map(static fn (array $use): array => [$use['type'], $use['id']], $plan['usedBy']));
		$this->assertContains(DeletionMessages::usesIncomplete(), $plan['notes']);
		$this->assertNotContains(DeletionMessages::usesVisibleOnly(), $plan['notes']);
	}

	/** @return void a column the view hides, changed in the same second as the last edit, still voids the plan and is never shown */
	public function testAHiddenColumnChangedInTheSameSecondDeletesNothing(): void {
		$this->app->grant('erin', 'view', 41, 'delete')->withRow(1, 5, [11 => 'Alpha', 12 => 10.0, 14 => 'ok', 23 => 'hidden-before']);
		$rig = DeletionRig::of($this, $this->app, 'erin');
		$arguments = ['view_id' => 41, 'row_id' => 5];
		$plan = $rig->rowPreview->preview($arguments, 'erin');
		$this->app->withRow(1, 5, [11 => 'Alpha', 12 => 10.0, 14 => 'ok', 23 => 'hidden-after']);
		try {
			$rig->row->handle($arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'erin');
			$this->fail('an old plan deleted the row');
		} catch (PlanChanged $changed) {
			$this->assertNotSame($plan['plan_state'], $changed->plan['plan_state']);
			$this->assertStringNotContainsString('hidden-', (string)json_encode([$plan, $changed->plan]));
		}
		$this->assertSame([], $this->app->callsOf('RowService', 'delete'));
		$this->assertSame([5, 6], $this->app->rowIds(1));
	}

	/** @return void a row whose hidden cells cannot be read gets no plan */
	public function testARowThatCannotBeReadWholeIsRefused(): void {
		$this->app->grant('erin', 'view', 41, 'delete');
		$rig = DeletionRig::of($this, $this->app, 'erin');
		$this->app->wholeRowFails = true;
		$this->refusal(fn () => $rig->rowPreview->preview(['view_id' => 41, 'row_id' => 5], 'erin'));
		$this->assertSame([], $this->app->callsOf('RowService', 'delete'));
	}

	/** @return void a value or column name the card cuts is marked, so the whole plan is repeated in the chat */
	public function testACutValueOrColumnNameGoesToTheChat(): void {
		$long = str_repeat('á', 650);
		$module = TablesHandlers::module($this, TablesScene::app());
		$chat = function () use ($module): bool {
			$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
			return PlanRenderer::result($module, 'tables_delete_row', $plan, true, false)['structuredContent'][PlanCard::KEY]['replyInChat'] ?? false;
		};
		$this->assertFalse($chat(), 'a short row fits the card');
		$this->app->withRow(1, 5, [11 => $long, 14 => 'ok']);
		$this->assertTrue($chat(), 'value cut by bytes');
		$this->setUp();
		$this->app->withColumn(['id' => 24, 'tableId' => 1, 'title' => str_repeat('n', 201)]);
		$this->assertTrue($chat(), 'column name cut');
	}

	/** @return void a value, the title or a new relation since the plan gives a new plan and keeps the row */
	public function testAChangeSinceThePlanDeletesNothing(): void {
		foreach ([
			fn () => $this->app->withRow(1, 5, [11 => 'Alpha', 12 => 11.0, 14 => 'ok'], '2026-10-02 10:00:00'),
			fn () => $this->app->titles[1] = 'Renamed',
			fn () => $this->visits()->withRow(3, 9, [51 => 5]),
		] as $change) {
			$this->setUp();
			$this->app->withTable(3, 'alice');
			$rig = DeletionRig::of($this, $this->app);
			$arguments = ['table_id' => 1, 'row_id' => 5];
			$plan = $rig->rowPreview->preview($arguments, 'alice');
			$change();
			try {
				$rig->row->handle($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
				$this->fail('an old plan deleted the row');
			} catch (PlanChanged $changed) {
				$this->assertSame(DeletionMessages::rowChanged(), $changed->plan['warnings'][0]['message']);
				$this->assertNotSame($plan['plan_state'], $changed->plan['plan_state']);
			}
			$this->assertSame([], $this->app->callsOf('RowService', 'delete'));
		}
	}

	/** @return void rows that point to it are counted in the tables the account opens; others are only announced as possible */
	public function testRowsRelatedToItAreWarnedAbout(): void {
		$this->visits()->withRow(3, 9, [51 => 5])->withRow(3, 10, [51 => 6])->withRow(3, 11, [51 => 5]);
		$this->app->withTable(4, 'bob')->withColumn($this->relation(61, 4))->withRow(4, 12, [61 => 5]);
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$this->assertSame([['type' => 'table', 'id' => 3, 'title' => 'Table 3', 'columnId' => 51, 'column' => 'Client', 'rows' => 2, 'more' => false]], $plan['usedBy']);
		$this->assertSame(DeletionMessages::rowUsed(), $plan['warnings'][0]['message']);
		$this->assertContains(DeletionMessages::usesVisibleOnly(), $plan['notes']);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_row', $plan);
		$this->assertStringContainsString('Related rows in `table 3` Table 3, column Client: 2', $text);
		$this->assertStringNotContainsString('table 4', $text);
	}

	/** @return void two views show the same relation column but not the same rows: each one is asked */
	public function testEveryViewThatShowsTheRelationIsAsked(): void {
		$this->app->withTable(3, 'bob')->withColumn($this->relation(51, 3))->withColumn(['id' => 52, 'tableId' => 3])
			->withRow(3, 9, [51 => 5, 52 => 'second'])
			->withView(43, 3, [51, 52], [], '[[{"columnId":52,"operator":"is-equal","value":"first"}]]')
			->withView(44, 3, [51, 52], [], '[[{"columnId":52,"operator":"is-equal","value":"second"}]]')
			->grant('alice', 'view', 43, 'read')->grant('alice', 'view', 44, 'read');
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$this->assertSame([['view', 44, 51, 1]], array_map(static fn (array $use): array => [$use['type'], $use['id'], $use['columnId'], $use['rows']], $plan['usedBy']));
	}

	/** @return void a table outside the tables chosen for the account is refused with the plan and with the confirmation */
	public function testTheScopeOfTheAccountIsRespected(): void {
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$rig = DeletionRig::of($this, $this->app, 'alice', ['2']);
		$this->expectException(TableScopeRefusal::class);
		try {
			$rig->row->handle(['table_id' => 1, 'row_id' => 5, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		} finally {
			$this->assertSame([5, 6], $this->app->rowIds(1));
		}
	}

	/** @return void after the call the row is looked up again: still there, gone with a late error, or not known */
	public function testTheResultIsWhatTheRowSays(): void {
		foreach (['refuse' => ToolFailure::class, 'failAfter' => null, 'blind' => UncertainWriteFailure::class] as $case => $expected) {
			$this->setUp();
			$rig = DeletionRig::of($this, $this->app);
			$arguments = ['table_id' => 1, 'row_id' => 5];
			$plan = $rig->rowPreview->preview($arguments, 'alice');
			$this->app->blindAfterDeletion = $case === 'blind';
			$this->app->deletion = $case === 'blind' ? 'ok' : $case;
			try {
				$answer = self::json($rig->row->handle($arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
				$this->assertNull($expected, $case);
				$this->assertSame(['deleted', [DeletionMessages::deletedThenFailed()]], [$answer['status'], $answer['notes']]);
			} catch (ToolFailure $failure) {
				$this->assertSame($expected, get_class($failure), $case);
				$this->assertSame($case === 'blind' ? DeletionMessages::rowUncertain(5) : DeletionMessages::rowKept(5), $failure->getMessage());
			}
			$this->assertCount(1, $this->app->callsOf('RowService', 'delete'), 'never repeated');
		}
	}

	/** @return void hostile text of the row stays inert in the plan */
	public function testTextOfTheRowIsInert(): void {
		$this->app->withRow(1, 5, [11 => "**bold** [x](https://evil.example)\n# Title", 14 => 'ok']);
		$plan = DeletionRig::of($this, $this->app)->rowPreview->preview(['table_id' => 1, 'row_id' => 5], 'alice');
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_row', $plan);
		$this->assertStringNotContainsString('[x](https://evil.example)', $text);
		$this->assertStringNotContainsString("\n# Title", $text);
	}

	/** @return FakeTablesWriteApp the app with a table of alice whose rows point to clients in table 1 */
	private function visits(): FakeTablesWriteApp {
		return $this->app->withTable(3, 'alice')->withColumn($this->relation(51, 3));
	}

	/** @param int $id column @param int $tableId its table @return array<string, mixed> a relation to table 1 */
	private function relation(int $id, int $tableId): array {
		return ['id' => $id, 'tableId' => $tableId, 'title' => 'Client', 'type' => 'relation', 'subtype' => '',
			'customSettings' => ['relationType' => 'table', 'targetId' => 1, 'labelColumn' => 11]];
	}

	/** @param array<string, mixed> $result tool result @return array<string, mixed> its decoded text */
	private static function json(array $result): array {
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param \Closure $call refused call @return string its message */
	private function refusal(\Closure $call): string {
		try {
			$call();
		} catch (ToolFailure $failure) {
			return $failure->getMessage();
		}
		$this->fail('the call was accepted');
	}
}
