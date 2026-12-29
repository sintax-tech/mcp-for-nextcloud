<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/CloneHarness.php';

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;
use OCA\Mcp\Modules\Forms\Presentation\CloneMessages;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\TestCase;

/** Real clone policy, plan, attempt and readback. */
final class CloneFlowTest extends TestCase {
	public function testThirdPartyFormCopyRequiresSharedConfirmationAndIsPrivate(): void {
		$rig = new CloneHarness();
		$rig->forms[1]['title'] = "Survey\u{202e}";
		$before = $rig->forms[1];
		$flow = $this->flow($rig);
		$args = ['form_id' => 1];
		$plan = $flow->preview(CloneFlow::FORM, $args, 'alice');
		self::assertSame('Survey�', $plan['title']);
		self::assertTrue($plan['confirmationEmail']['enabled']);
		self::assertTrue($plan['confirmationEmail']['copiesRecipientQuestion']);
		self::assertStringNotContainsString('private subject', json_encode($plan));
		self::assertStringNotContainsString('fixture-private-link', json_encode($plan));
		$request = $args + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		$prompt = $flow->handle(CloneFlow::FORM, $request, 'alice');
		self::assertTrue(json_decode($prompt['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $rig->calls);
		$reply = $flow->handle(CloneFlow::FORM, $request + ['confirm_shared' => true], 'alice');
		$result = json_decode($reply['content'][0]['text'], true);
		self::assertSame(2, $result['formId']);
		self::assertTrue($result['private']);
		self::assertSame(0, $result['submissionCount']);
		self::assertSame($before, $rig->forms[1]);
		self::assertSame($rig->questions[2][0]['id'], $rig->forms[2]['confirmationEmailQuestionId']);
		self::assertSame(['form', 1], $rig->calls[0]);
	}

	public function testQuestionCopyPreservesGridSettingsAndRequiresFreshSharedPlan(): void {
		$rig = new CloneHarness();
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'question_id' => 4, 'position' => 1];
		$plan = $flow->preview(CloneFlow::QUESTION, $args, 'alice');
		$rig->questions[1][1]['name'] = 'new name';
		try {
			$flow->handle(CloneFlow::QUESTION, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('Expected newer native state');
		} catch (PlanChanged $error) {
			self::assertSame(4, $error->plan['questionId']);
		}
		self::assertSame([], $rig->calls);
		$plan = $flow->preview(CloneFlow::QUESTION, $args, 'alice');
		$reply = $flow->handle(CloneFlow::QUESTION, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		$data = json_decode($reply['content'][0]['text'], true);
		self::assertSame(5, $data['questionId']);
		self::assertSame(1, $data['position']);
		self::assertSame(['question', 1, 4, 1], $rig->calls[0]);
		self::assertSame(['questionType' => 'radio'], $rig->questions[1][2]['extraSettings']);
	}

	public function testMissingNativeAccessAndInactiveQuestionAreRefusedBeforeAttempt(): void {
		$rig = new CloneHarness();
		$flow = $this->flow($rig);
		foreach ([[CloneFlow::FORM, ['form_id' => 999]], [CloneFlow::QUESTION, ['form_id' => 1, 'question_id' => 999]]] as [$tool, $args]) {
			try {
				$flow->preview($tool, $args, 'alice');
				self::fail('Expected uniform refusal');
			} catch (ToolFailure $error) {
				self::assertSame(CloneMessages::refused(), $error->getMessage());
			}
		}
		self::assertSame([], $rig->calls);
	}

	public function testIncompleteNativeCopiesAreMarkedUncertain(): void {
		foreach ([CloneFlow::FORM, CloneFlow::QUESTION] as $tool) {
			$rig = new CloneHarness();
			$rig->breakCopy = true;
			$flow = $this->flow($rig);
			$args = ['form_id' => 1] + ($tool === CloneFlow::QUESTION ? ['question_id' => 4] : []);
			$plan = $flow->preview($tool, $args, 'alice');
			try {
				$flow->handle($tool, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
				self::fail('Native partial copy appeared complete');
			} catch (UncertainWriteFailure $error) {
				self::assertSame(CloneMessages::uncertain(), $error->getMessage());
				self::assertSame(0, $error->getCode());
			}
			self::assertCount(1, $rig->calls);
		}
	}

	private function flow(CloneHarness $rig): CloneFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
