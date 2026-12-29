<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanRenderer};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Presentation\{DeletionMessages, RowWriteMessages};
use OCA\Mcp\Modules\Tables\Tools\DeleteView;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\{DeletionRig, FakeTablesWriteApp, TablesHandlers, TablesScene, WriteScene};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/tables_application.php';

/** tables_delete_view: who loses access, the applications and relations that use the view, and what is said when Tables fails. */
final class DeleteViewTest extends TestCase {
	private FakeTablesWriteApp $app;

	/** @return void the write scene, with view 41 shared, in an application and used by a relation */
	protected function setUp(): void {
		$this->app = WriteScene::app();
		$this->app->sharing('view', 41, 'user', 'bob', 'create')->sharing('view', 41, 'user', 'carol', 'read')->sharing('view', 41, 'group', 'staff', 'read')
			->sharing('view', 41, 'group', 'sales', 'read')->sharing('view', 41, 'link', 'secret-token', 'read')
			->sharing('table', 1, 'group', 'sales', 'read')
			->withApplication(8, 'Portal', ['alice'], [41])->withApplication(9, 'Private', ['bob'], [41])->withApplication(10, 'Other', ['alice'], [42]);
	}

	/** @return void the plan says who loses access, what it can see and what stays, and one confirmation deletes only the view */
	public function testTheOwnerDeletesAView(): void {
		$this->assertSame(['delete', ['tables.native_deletion_api']], [DeleteView::definition()->operation, DeleteView::definition()->requires]);
		$this->app->withTable(3, 'alice')->withColumn(['id' => 51, 'tableId' => 3, 'title' => 'Client', 'type' => 'relation', 'subtype' => '',
			'customSettings' => ['relationType' => 'view', 'targetId' => 41, 'labelColumn' => 11]]);
		$rig = DeletionRig::of($this, $this->app);
		$plan = $rig->viewPreview->preview(['view_id' => 41], 'alice');
		$this->assertSame([], $this->app->callsOf('ViewService', 'delete'), 'the plan deletes nothing');
		$this->assertSame([['viewId' => 41, 'url' => TablesScene::BASE . '#/view/41', 'title' => 'View 41'], ['tableId' => 1, 'title' => 'Table 1']], [$plan['target'], $plan['table']]);
		// Carol opens the whole table and sales has it shared: neither loses it. The members of staff may have another way.
		$this->assertSame([
			['type' => 'user', 'id' => 'bob', 'name' => 'Bob', 'access' => 'lost'], ['type' => 'user', 'id' => 'carol', 'name' => 'Carol', 'access' => 'kept'],
			['type' => 'group', 'id' => 'staff', 'name' => 'Staff', 'access' => 'unknown'], ['type' => 'group', 'id' => 'sales', 'name' => 'Sales', 'access' => 'kept'],
			['type' => 'link', 'access' => 'lost'],
		], $plan['sharesRemoved']);
		$this->assertSame([[['columnId' => 14, 'column' => 'Secret', 'operator' => 'is-equal', 'value' => 'ok']]], $plan['filter']);
		$this->assertSame([['id' => 8, 'name' => 'Portal']], $plan['applications']);
		$this->assertSame([['type' => 'table', 'id' => 3, 'title' => 'Table 3', 'columnId' => 51, 'column' => 'Client']], $plan['usedBy']);
		$this->assertSame([DeletionMessages::rowsStay(), DeletionMessages::applicationsVisibleOnly(), DeletionMessages::viewUsesVisibleOnly(), DeletionMessages::shared(true)], $plan['notes']);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_view', $plan);
		foreach (['`view 41` View 41', 'Loses access: Bob (`bob`)', 'Share removed, may lose access: group Staff (`staff`)', 'Share removed, still has access another way: Carol (`carol`)',
			'Saved filter, group 1: **Secret** `is-equal` ok', 'Loses access: ' . DeletionMessages::publicLink(),
			'Leaves the application: Portal', DeletionMessages::viewPlan(), DeletionMessages::viewUsed()] as $shown) {
			$this->assertStringContainsString($shown, $text);
		}
		$this->assertStringNotContainsString('secret-token', (string)json_encode($plan));
		$this->assertStringNotContainsString('Private', (string)json_encode($plan));

		$confirmed = ['view_id' => 41, 'confirm' => true, 'plan_state' => $plan['plan_state']];
		$this->assertTrue($plan['shared']);
		$asked = $this->json($rig->view->handle($confirmed, 'alice'));
		$this->assertSame(['shared', DeletionMessages::shared(true)], [$asked['scope'], $asked['message']]);
		$this->assertTrue($this->app->hasView(41));
		$receipt = $this->json($rig->view->handle($confirmed + ['confirm_shared' => true], 'alice'));
		$this->assertSame(['deleted', $plan['target'], $plan['table'], [DeletionMessages::rowsStay()]], [$receipt['status'], $receipt['target'], $receipt['table'], $receipt['notes']]);
		$this->assertFalse($this->app->hasView(41));
		$this->assertSame([5, 6], $this->app->rowIds(1));
		$this->assertSame([[41, 'alice']], $this->app->callsOf('ViewService', 'delete'));
	}

	/** @return void who manages only the view deletes it with the shared confirmation, and is told the other accesses are not known */
	public function testWhoManagesOnlyTheViewConfirmsTheSharedChange(): void {
		$this->app->grant('erin', 'view', 41, 'manage');
		$rig = DeletionRig::of($this, $this->app, 'erin');
		$plan = $rig->viewPreview->preview(['view_id' => 41], 'erin');
		$this->assertSame([['bob', 'unknown'], ['carol', 'unknown'], ['staff', 'unknown'], ['sales', 'unknown'], [null, 'lost']],
			array_map(static fn (array $share): array => [$share['id'] ?? null, $share['access']], $plan['sharesRemoved']));
		$this->assertSame([[['hidden' => true]]], $plan['filter'], 'a rule on a column the view hides');
		$this->assertTrue($plan['shared']);
		$this->assertContains(DeletionMessages::tableAccessUnknown(), $plan['notes']);
		$this->assertContains(RowWriteMessages::shared(), $plan['notes']);
		$confirmed = ['view_id' => 41, 'confirm' => true, 'plan_state' => $plan['plan_state']];
		$this->assertSame('shared', $this->json($rig->view->handle($confirmed, 'erin'))['scope']);
		$this->assertTrue($this->app->hasView(41));
		$this->assertSame('deleted', $this->json($rig->view->handle($confirmed + ['confirm_shared' => true], 'erin'))['status']);
	}

	/** @return void a view the account cannot open reads as missing, and one it does not manage is refused */
	public function testOnlyAManagerDeletes(): void {
		foreach (['dave' => CommonMessages::notFound(), 'carol' => CommonMessages::forbidden()] as $user => $message) {
			try {
				DeletionRig::of($this, $this->app, $user)->viewPreview->preview(['view_id' => 41], $user);
				$this->fail($user . ' got a plan');
			} catch (ToolFailure $refusal) {
				$this->assertSame($message, $refusal->getMessage());
			}
		}
	}

	/** @return void a view without its own share asks when others have its table or an application shows it, listed in the plan or not */
	public function testAViewOthersReachAnotherWayNeedsTheSharedConfirmation(): void {
		foreach ([
			fn () => $this->app->sharing('table', 1, 'user', 'bob', 'read', 'manage'),
			fn () => $this->app->withApplication(8, 'Portal', ['alice', 'bob'], [42]),
			fn () => $this->app->withApplication(9, 'Private', ['bob'], [42]),
			fn () => $this->app->withApplication(9, 'Private', ['bob'], [], [1]),
		] as $index => $reach) {
			$this->app = WriteScene::app()->withView(42, 1, [11]);
			$reach();
			$rig = DeletionRig::of($this, $this->app);
			$plan = $rig->viewPreview->preview(['view_id' => 42], 'alice');
			$this->assertSame([[], $index === 1 ? 1 : 0, true], [$plan['sharesRemoved'], count($plan['applications']), $plan['shared'] ?? false], (string)$index);
			$this->assertContains(DeletionMessages::shared(true), $plan['notes']);
			$confirmed = ['view_id' => 42, 'confirm' => true, 'plan_state' => $plan['plan_state']];
			$this->assertSame('shared', $this->json($rig->view->handle($confirmed, 'alice'))['scope']);
			$this->assertTrue($this->app->hasView(42));
			$this->assertSame('deleted', $this->json($rig->view->handle($confirmed + ['confirm_shared' => true], 'alice'))['status']);
		}
	}

	/** @return void applications that cannot be read are announced and ask the shared confirmation */
	public function testAnUnknownAudienceCountsAsShared(): void {
		$this->app = WriteScene::app()->withView(42, 1, [11]);
		$this->app->unknownAudience = 'applications';
		$plan = DeletionRig::of($this, $this->app)->viewPreview->preview(['view_id' => 42], 'alice');
		$this->assertTrue($plan['shared']);
		$this->assertContains(DeletionMessages::audienceIncomplete(), $plan['notes']);
	}

	/** @return void the label of an option the filter names is part of what was approved */
	public function testARenamedOptionOfTheFilterGivesANewPlan(): void {
		$options = fn (string $label): FakeTablesWriteApp => $this->app->withColumn(['id' => 13, 'tableId' => 1, 'title' => 'Status', 'type' => 'selection', 'subtype' => '', 'selectionOptions' => [['id' => 2, 'label' => $label]]]);
		$options('Closed')->withView(41, 1, [11, 13], [], '[[{"columnId":13,"operator":"is-equal","value":"@selection-id-2"}]]');
		$rig = DeletionRig::of($this, $this->app);
		$plan = $rig->viewPreview->preview(['view_id' => 41], 'alice');
		$options('Archived');
		try {
			$rig->view->handle(['view_id' => 41, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			$this->fail('an old plan deleted the view');
		} catch (PlanChanged $changed) {
			$this->assertSame(['Closed', 'Archived'], [$plan['filter'][0][0]['value'], $changed->plan['filter'][0][0]['value']]);
		}
		$this->assertTrue($this->app->hasView(41));
	}

	/** @return void a view of a table nobody else has needs one confirmation, and a share of another view does not change that */
	public function testAPrivateViewNeedsOneConfirmation(): void {
		$this->app = WriteScene::app()->withView(42, 1, [11])->sharing('view', 41, 'user', 'bob', 'read');
		$rig = DeletionRig::of($this, $this->app);
		$plan = $rig->viewPreview->preview(['view_id' => 42], 'alice');
		$this->assertSame([[], [], false], [$plan['filter'], $plan['sharesRemoved'], isset($plan['shared'])]);
		$this->assertSame('deleted', $this->json($rig->view->handle(['view_id' => 42, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'))['status']);
	}

	/** @return void a person with another view of the table keeps an access */
	public function testAnotherViewOfTheTableIsAnAccess(): void {
		$this->app->withView(42, 1, [11])->grant('bob', 'view', 42, 'read');
		$plan = DeletionRig::of($this, $this->app)->viewPreview->preview(['view_id' => 41], 'alice');
		$this->assertSame(['bob', 'kept'], [$plan['sharesRemoved'][0]['id'], $plan['sharesRemoved'][0]['access']]);
	}

	/** @return void the saved filter is shown whole, with the label of an option, and text of others stays inert */
	public function testTheSavedFilterIsShownInert(): void {
		$this->app->withView(41, 1, [11, 13], [], json_encode([
			[['columnId' => 11, 'operator' => 'contains', 'value' => "[x](https://evil.example)\n# Title"], ['columnId' => 13, 'operator' => 'is-equal', 'value' => '@selection-id-2']],
			[['columnId' => -4, 'operator' => 'is-lower-than', 'value' => '2026-01-01']],
		]));
		$plan = DeletionRig::of($this, $this->app)->viewPreview->preview(['view_id' => 41], 'alice');
		$this->assertSame(['Status', 'Closed'], [$plan['filter'][0][1]['column'], $plan['filter'][0][1]['value']]);
		$this->assertContains(DeletionMessages::filterGroups(), $plan['notes']);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_view', $plan);
		$this->assertStringContainsString('Saved filter, group 2: **created at** `is-lower-than` 2026-01-01', $text);
		$this->assertStringContainsString('**Status** `is-equal` Closed', $text);
		$this->assertStringNotContainsString('[x](https://evil.example)', $text);
		$this->assertStringNotContainsString("\n# Title", $text);
	}

	/** @return void a stored filter Tables cannot read is announced, not shown as none */
	public function testAnUnreadableFilterIsAnnounced(): void {
		$this->app->withView(41, 1, [11], [], '{broken', null, []);
		$plan = DeletionRig::of($this, $this->app)->viewPreview->preview(['view_id' => 41], 'alice');
		$this->assertSame([[['hidden' => true]]], $plan['filter']);
	}

	/** @return void a new share, application or filter since the plan gives a new plan and keeps the view */
	public function testAChangeSinceThePlanDeletesNothing(): void {
		foreach ([
			fn () => $this->app->sharing('view', 41, 'user', 'frank', 'read'),
			fn () => $this->app->withApplication(11, 'New', ['alice'], [41]),
			fn () => $this->app->withView(41, 1, [11, 12]),
			fn () => $this->app->sharing('table', 1, 'group', 'staff', 'read'),
		] as $change) {
			$this->setUp();
			$rig = DeletionRig::of($this, $this->app);
			$plan = $rig->viewPreview->preview(['view_id' => 41], 'alice');
			$change();
			try {
				$rig->view->handle(['view_id' => 41, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
				$this->fail('an old plan deleted the view');
			} catch (PlanChanged $changed) {
				$this->assertSame(DeletionMessages::viewChanged(), $changed->plan['warnings'][0]['message']);
			}
			$this->assertTrue($this->app->hasView(41));
		}
	}

	/** @return void Tables removes the shares first, so a view that is still there is never called unchanged */
	public function testTheResultIsWhatTheViewSays(): void {
		foreach (['half' => DeletionMessages::viewKept(41), 'refuse' => DeletionMessages::viewKept(41), 'blind' => DeletionMessages::viewUncertain(41), 'failAfter' => null] as $case => $message) {
			$this->setUp();
			$rig = DeletionRig::of($this, $this->app);
			$plan = $rig->viewPreview->preview(['view_id' => 41], 'alice');
			$this->app->blindAfterDeletion = $case === 'blind';
			$this->app->deletion = $case === 'blind' ? 'ok' : $case;
			try {
				$answer = $this->json($rig->view->handle(['view_id' => 41, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice'));
				$this->assertNull($message, $case);
				$this->assertSame([DeletionMessages::rowsStay(), DeletionMessages::deletedThenFailed()], $answer['notes']);
			} catch (UncertainWriteFailure $failure) {
				$this->assertSame($message, $failure->getMessage(), $case);
			}
			$this->assertCount(1, $this->app->callsOf('ViewService', 'delete'), 'never repeated');
		}
	}

	/** @param array<string, mixed> $result tool result @return array<string, mixed> its decoded text */
	private function json(array $result): array {
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
