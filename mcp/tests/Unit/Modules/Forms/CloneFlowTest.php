<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/CloneHarness.php';

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanCardRows, PlanChanged, PlanState, PlanText};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;
use OCA\Mcp\Modules\Forms\Presentation\{CloneMessages, ClonePlan};
use PHPUnit\Framework\Attributes\DataProvider;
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
		self::assertSame('Survey�', $plan['target']['title']);
		self::assertStringContainsString('Confirming again can create another copy.', ClonePlan::render($plan));
		self::assertContains(['kind' => 'affected', 'text' => 'The source form belongs to bob.'],
			iterator_to_array(PlanCardRows::body(ClonePlan::render($plan), CloneFlow::FORM)));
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
		self::assertSame('Survey� - Copy', $result['title']);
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
		self::assertSame('Team & scores', $data['title']);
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
				self::assertSame($tool === CloneFlow::FORM
					? 'Forms could not verify form copy #2. Check that form in Forms before trying again.'
					: 'Forms could not verify question copy #5. Check that question in Forms before trying again.', $error->getMessage());
				self::assertSame(0, $error->getCode());
			}
			self::assertCount(1, $rig->calls);
		}
	}

	public function testOwnerQuestionCopyInSharedFormShowsRespondentImpact(): void {
		$rig = new CloneHarness();
		$rig->forms[1]['ownerId'] = 'alice';
		$rig->forms[1]['access'] = ['permitAllUsers' => false, 'showToAllUsers' => false];
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'question_id' => 4];
		$plan = $flow->preview(CloneFlow::QUESTION, $args, 'alice');
		self::assertTrue($plan['shared']);
		self::assertContains(['kind' => 'affected',
			'text' => 'People with edit access and people who can respond will see the new question immediately.'],
			iterator_to_array(PlanCardRows::body(ClonePlan::render($plan), CloneFlow::QUESTION)));
		$reply = $flow->handle(CloneFlow::QUESTION, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertTrue(json_decode($reply['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $rig->calls);
	}

	public function testRequestedPositionAfterTheLastQuestionAppendsAndExpiresThePlan(): void {
		$rig = new CloneHarness();
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'question_id' => 4, 'position' => 25];
		$plan = $flow->preview(CloneFlow::QUESTION, $args, 'alice');
		self::assertSame(3, $plan['position']);
		$text = ClonePlan::render($plan);
		self::assertStringContainsString('Duplicating the question changes the source form. This plan expires after the copy is made.', $text);
		self::assertStringNotContainsString('Confirming again can create another copy.', $text);
		$confirmed = $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']];
		$flow->handle(CloneFlow::QUESTION, $confirmed, 'alice');
		self::assertSame([['question', 1, 4, 3]], $rig->calls);
		try {
			$flow->handle(CloneFlow::QUESTION, $confirmed, 'alice');
			self::fail('Expected the copy to invalidate the confirmed plan');
		} catch (PlanChanged $error) {
			self::assertSame(4, $error->plan['position']);
		}
		self::assertCount(1, $rig->calls);
	}

	public function testOwnFormOpenToAllUsersStillRequiresSeparateConfirmation(): void {
		$rig = new CloneHarness();
		$rig->forms[1]['ownerId'] = 'alice';
		$rig->forms[1]['access'] = ['permitAllUsers' => true, 'showToAllUsers' => false];
		$rig->shares = [];
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'question_id' => 4];
		$plan = $flow->preview(CloneFlow::QUESTION, $args, 'alice');
		self::assertTrue($plan['shared']);
		$reply = $flow->handle(CloneFlow::QUESTION, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertTrue(json_decode($reply['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $rig->calls);
	}

	public function testClosedSharedFormPlanDistinguishesEditorsFromRespondents(): void {
		$rig = new CloneHarness();
		$rig->forms[1]['state'] = 1;
		$plan = $this->flow($rig)->preview(CloneFlow::QUESTION, ['form_id' => 1, 'question_id' => 4], 'alice');
		$text = ClonePlan::render($plan);
		self::assertContains(['kind' => 'affected',
			'text' => 'People with edit access will see the new question immediately. Respondents will see it when they can respond again.'],
			iterator_to_array(PlanCardRows::body($text, CloneFlow::QUESTION)));
		self::assertStringNotContainsString('People with edit access and people who can respond will see the new question immediately.', $text);
	}

	public function testFormCopyIsUncertainWhenTheOriginalChangesAfterTheAttempt(): void {
		$rig = new CloneHarness();
		$rig->changeSourceOnFormCopy = true;
		$flow = $this->flow($rig);
		$args = ['form_id' => 1];
		$plan = $flow->preview(CloneFlow::FORM, $args, 'alice');
		try {
			$flow->handle(CloneFlow::FORM, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('Expected the receipt to identify the unverified copy');
		} catch (UncertainWriteFailure $error) {
			self::assertStringContainsString('Forms could not verify form copy #2.', $error->getMessage());
		}
		self::assertSame([['form', 1]], $rig->calls);
		self::assertSame('About', $rig->forms[2]['description']);
		self::assertSame('Source changed after the attempt', $rig->forms[1]['description']);
	}

	public function testFinalWritePolicyCanRefuseAnOtherwiseCurrentPlan(): void {
		$rig = new CloneHarness();
		$flow = $this->flow($rig);
		$args = ['form_id' => 1];
		$plan = $flow->preview(CloneFlow::FORM, $args, 'alice');
		$rig->writeAllowed = false;
		try {
			$flow->handle(CloneFlow::FORM, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('Expected the final admission check to refuse');
		} catch (ToolFailure $error) {
			self::assertSame('Write revoked before copying.', $error->getMessage());
		}
		self::assertSame([], $rig->calls);
	}

	public static function questionBoundaries(): iterable {
		yield 'archived' => [['state' => 2], null, CloneMessages::questionUnavailable()];
		yield 'locked by another person' => [['lockedBy' => 'bob', 'lockedUntil' => PHP_INT_MAX], null, CloneMessages::questionUnavailable()];
		yield '200 active questions' => [[], 200, CloneMessages::questionUnavailable()];
		yield 'position overflow' => [[], 2147483647, CloneMessages::limit()];
	}

	#[DataProvider('questionBoundaries')]
	public function testQuestionCopyBoundaries(array $fields, ?int $order, string $message): void {
		$rig = new CloneHarness();
		$rig->forms[1] = $fields + $rig->forms[1];
		if ($order === 200) {
			for ($n = 3; $n <= 200; $n++) {
				$rig->questions[1][] = ['id' => 100 + $n, 'order' => $n] + $rig->questions[1][0];
			}
		} elseif ($order !== null) {
			$rig->questions[1][1]['order'] = $order;
		}
		$this->assertRefused($rig, CloneFlow::QUESTION, ['form_id' => 1, 'question_id' => 4], $message);
	}

	public function testNeighboringVersionIsRefusedEvenWithTheSameNativeMethods(): void {
		$rig = new CloneHarness();
		$rig->version = '5.5.1';
		$this->assertRefused($rig, CloneFlow::FORM, ['form_id' => 1], CloneMessages::unavailable());
		$this->assertRefused($rig, CloneFlow::QUESTION, ['form_id' => 1, 'question_id' => 4], CloneMessages::unavailable());
	}

	public function testLocalizedTitleSuffixCountsTowardTheNativeCharacterLimit(): void {
		$rig = new CloneHarness();
		$rig->copySuffix = "K\u{00f3}pia longa";
		$rig->forms[1]['title'] = str_repeat("\u{00e1}", 256 - 3 - mb_strlen($rig->copySuffix, 'UTF-8'));
		$plan = $this->flow($rig)->preview(CloneFlow::FORM, ['form_id' => 1], 'alice');
		self::assertSame(256, mb_strlen($plan['copyTitle'], 'UTF-8'));
		$rig->forms[1]['title'] .= 'X';
		$this->assertRefused($rig, CloneFlow::FORM, ['form_id' => 1], CloneMessages::titleLimit());
	}

	public static function unverifiedCopyFields(): iterable {
		yield 'access' => [['access' => ['permitAllUsers' => true, 'showToAllUsers' => false]]];
		yield 'expiration' => [['expires' => 20]];
		yield 'opening' => [['opens' => 10]];
		yield 'expiration display' => [['showExpiration' => true]];
		yield 'anonymity' => [['isAnonymous' => true]];
		yield 'shares' => [[], [['id' => 2]]];
		yield 'responses' => [[], [], 1];
		yield 'owner' => [['ownerId' => 'bob']];
	}

	#[DataProvider('unverifiedCopyFields')]
	public function testFormReceiptRequiresPrivateVerifiedReadback(array $fields, array $shares = [], int $submissions = 0): void {
		$rig = new CloneHarness();
		$rig->copyFields = $fields;
		$rig->copyShares = $shares;
		$rig->copySubmissions = $submissions;
		$flow = $this->flow($rig);
		$args = ['form_id' => 1];
		$plan = $flow->preview(CloneFlow::FORM, $args, 'alice');
		$this->expectException(UncertainWriteFailure::class);
		$this->expectExceptionMessage('Forms could not verify form copy #2.');
		$flow->handle(CloneFlow::FORM, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
	}

	public function testCardOffersExactCloneTargetsAndMarksFlattenedTitles(): void {
		foreach ([CloneFlow::FORM, CloneFlow::QUESTION] as $tool) {
			$rig = new CloneHarness();
			$flow = $this->flow($rig);
			$args = ['form_id' => 1] + ($tool === CloneFlow::QUESTION ? ['question_id' => 4] : []);
			foreach (['Survey' => false, "Survey  for\n2026" => true] as $title => $inexact) {
				$rig->forms[1]['title'] = $title;
				$plan = $flow->preview($tool, $args, 'alice');
				$body = PlanText::forCard(fn (): string => ClonePlan::render($plan));
				$card = PlanCard::make('plan', 'Duplicate', PlanCardRows::body($body, $tool));
				self::assertSame($inexact ? 'Form #1: Survey for 2026' : 'Form #1: **Survey**', $card['rows'][0]['text']);
				self::assertSame($inexact, $card['replyInChat'] ?? false);
			}
		}
	}

	public function testCardRequiresChatWhenOnlyTheCopyTitleIsFlattened(): void {
		$rig = new CloneHarness();
		$tool = CloneFlow::FORM;
		$plan = $this->flow($rig)->preview($tool, ['form_id' => 1], 'alice');
		$plan['copyTitle'] = "Survey -  Localized\ncopy";
		$body = PlanText::forCard(fn (): string => ClonePlan::render($plan));
		$rows = iterator_to_array(PlanCardRows::body($body, $tool));
		self::assertSame('Form #1: **Survey**', $rows[0]['text']);
		self::assertSame('Copy title: Survey - Localized copy', $rows[1]['text']);
		self::assertArrayHasKey(PlanText::ITEM, $rows[1]);
		self::assertArrayHasKey(PlanText::INEXACT, $rows[1]);
	}

	private function assertRefused(CloneHarness $rig, string $tool, array $args, string $message): void {
		try {
			$this->flow($rig)->preview($tool, $args, 'alice');
			self::fail('Expected the plan to be refused');
		} catch (ToolFailure $error) {
			self::assertSame($message, $error->getMessage());
		}
		self::assertSame([], $rig->calls);
	}

	private function flow(CloneHarness $rig): CloneFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
