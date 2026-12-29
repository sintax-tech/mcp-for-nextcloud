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
		// Carol opens the whole table and sales has it shared: neither loses it.
		$this->assertSame([['type' => 'user', 'id' => 'bob', 'name' => 'Bob'], ['type' => 'group', 'id' => 'staff', 'name' => 'Staff'], ['type' => 'link']], $plan['losesAccess']);
		$this->assertSame([['id' => 8, 'name' => 'Portal']], $plan['applications']);
		$this->assertSame([['type' => 'table', 'id' => 3, 'title' => 'Table 3', 'columnId' => 51, 'column' => 'Client']], $plan['usedBy']);
		$this->assertSame([DeletionMessages::rowsStay(), DeletionMessages::applicationsVisibleOnly(), DeletionMessages::viewUsesVisibleOnly()], $plan['notes']);
		$text = PlanRenderer::render(TablesHandlers::module($this, TablesScene::app()), 'tables_delete_view', $plan);
		foreach (['`view 41` View 41', 'Loses access: Bob (`bob`)', 'Loses access: group Staff (`staff`)', 'Loses access: ' . DeletionMessages::publicLink(),
			'Leaves the application: Portal', DeletionMessages::viewPlan(), DeletionMessages::viewUsed()] as $shown) {
			$this->assertStringContainsString($shown, $text);
		}
		$this->assertStringNotContainsString('secret-token', (string)json_encode($plan));
		$this->assertStringNotContainsString('Private', (string)json_encode($plan));

		$receipt = $this->json($rig->view->handle(['view_id' => 41, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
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
		$this->assertSame(['bob', 'carol', 'staff', 'sales', null], array_map(static fn (array $r): ?string => $r['id'] ?? null, $plan['losesAccess']));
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

	/** @return void a new share, application or filter since the plan gives a new plan and keeps the view */
	public function testAChangeSinceThePlanDeletesNothing(): void {
		foreach ([
			fn () => $this->app->sharing('view', 41, 'user', 'frank', 'read'),
			fn () => $this->app->withApplication(11, 'New', ['alice'], [41]),
			fn () => $this->app->withView(41, 1, [11, 12]),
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
				$answer = $this->json($rig->view->handle(['view_id' => 41, 'confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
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
