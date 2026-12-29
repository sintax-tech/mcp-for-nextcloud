<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/LinkHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Presentation\{LinkMessages, SettingsMessages, ShareMessages, SharePlan};
use OCA\Mcp\Modules\Forms\Sharing\LinkFlow;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use PHPUnit\Framework\TestCase;

/** Public link plans expose constraints while only the created owner receipt contains a credential. */
final class LinkFlowTest extends TestCase {
	use ReadsWriteOutcome;

	public function testPlanAndSharedConfirmationNeverRevealTheCredential(): void {
		$rig = new LinkHarness();
		$flow = $this->flow($rig);
		$plan = $flow->preview(LinkFlow::CREATE, ['form_id' => 1], 'alice');
		self::assertContains(LinkMessages::audience(), $plan['notes']);
		self::assertSame(12, $plan['participation']['maxSubmissions']);
		self::assertSame(gmdate(DATE_RFC3339, $rig->expires), $plan['participation']['expires']);
		foreach ($rig->tokens as $token) {
			self::assertFalse(str_contains(SharePlan::render($plan), $token));
		}
		$args = ['form_id' => 1, 'confirm' => true, 'plan_state' => $plan['plan_state']];
		$prompt = $flow->handle(LinkFlow::CREATE, $args, 'alice');
		self::assertTrue(json_decode($prompt['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $rig->calls);
		$receipt = $flow->handle(LinkFlow::CREATE, $args + ['confirm_shared' => true], 'alice');
		$data = json_decode($receipt['content'][0]['text'], true);
		self::assertSame('applied', $data['status']);
		self::assertTrue(str_ends_with($data['url'], '/' . $rig->tokens[$data['shareId']]));
		self::assertFalse(str_contains($receipt['content'][0]['text'], $rig->tokens[5]));
	}

	public function testUnsetConditionsAreNamedInThePlan(): void {
		$rig = new LinkHarness();
		$rig->expires = $rig->max = 0;
		$flow = $this->flow($rig);
		$plan = $flow->preview(LinkFlow::CREATE, ['form_id' => 1], 'alice');
		self::assertSame(SettingsMessages::noDate(), $plan['participation']['expires']);
		self::assertSame(LinkMessages::noLimit(), $plan['participation']['maxSubmissions']);
	}

	/**
	 * The change may exist, so it is told apart from a refusal, and nothing of the native failure comes along.
	 *
	 * @dataProvider links
	 * @param string $tool Published public-link tool.
	 * @param array<string,int> $args Its arguments.
	 */
	public function testAChangeThatCannotBeVerifiedIsUncertain(string $tool, array $args): void {
		$rig = new LinkHarness();
		$rig->broken = true;
		$flow = $this->flow($rig);
		$plan = $flow->preview($tool, $args, 'alice');
		$confirmed = $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']];
		$failure = self::incompleteAnswer(static fn (): array => $flow->handle($tool, $confirmed, 'alice'));
		self::assertInstanceOf(UncertainWriteFailure::class, $failure);
		self::assertSame(LinkMessages::uncertain(), $failure->getMessage());
		self::assertNull($failure->getPrevious(), 'the native failure may carry the credential');
		self::assertCount(1, $rig->calls);
	}

	/** @return array<string, array{string, array<string,int>}> Each public-link tool with its arguments. */
	public static function links(): array {
		return ['create' => [LinkFlow::CREATE, ['form_id' => 1]], 'revoke' => [LinkFlow::REVOKE, ['form_id' => 1, 'share_id' => 5]]];
	}

	public function testRevocationIsAvailableWhenCreationIsDisabled(): void {
		$rig = new LinkHarness();
		$rig->publicAllowed = false;
		$flow = $this->flow($rig);
		try {
			$flow->preview(LinkFlow::CREATE, ['form_id' => 1], 'alice');
			self::fail('Disabled link creation reached the plan');
		} catch (ToolFailure $error) {
			self::assertSame(LinkMessages::disabled(), $error->getMessage());
		}
		$args = ['form_id' => 1, 'share_id' => 5];
		$plan = $flow->preview(LinkFlow::REVOKE, $args, 'alice');
		$receipt = $flow->handle(LinkFlow::REVOKE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame(5, json_decode($receipt['content'][0]['text'], true)['removedShareId']);
		self::assertSame([6], $rig->ids());
		self::assertFalse(str_contains($receipt['content'][0]['text'], $rig->tokens[5]));
	}

	public function testRevocationRejectsOtherFormLinksAndCollaboratorShares(): void {
		$rig = new LinkHarness();
		$rig->rows[6]['formId'] = 2;
		$flow = $this->flow($rig);
		$valid = $flow->preview(LinkFlow::REVOKE, ['form_id' => 1, 'share_id' => 5], 'alice');
		$otherForm = $flow->preview(LinkFlow::REVOKE, ['form_id' => 2, 'share_id' => 6], 'alice');
		self::assertSame(6, $otherForm['before']['shareId']);

		foreach ([6, 7] as $shareId) {
			$args = ['form_id' => 1, 'share_id' => $shareId];
			try {
				$flow->preview(LinkFlow::REVOKE, $args, 'alice');
				self::fail('An unrelated share reached the revoke plan');
			} catch (ToolFailure $error) {
				self::assertSame(ShareMessages::refused(), $error->getMessage());
			}

			try {
				$flow->handle(LinkFlow::REVOKE, $args + ['confirm' => true, 'confirm_shared' => true,
					'plan_state' => $valid['plan_state']], 'alice');
				self::fail('An unrelated share reached the revoke execution');
			} catch (ToolFailure $error) {
				self::assertSame(ShareMessages::refused(), $error->getMessage());
			}
		}
		self::assertSame([], $rig->calls);
		self::assertSame([5, 6, 7], array_keys($rig->rows));
	}

	private function flow(LinkHarness $rig): LinkFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
