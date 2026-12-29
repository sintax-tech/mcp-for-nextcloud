<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/DeleteFormHarness.php';

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Deletion\DeleteFormFlow;
use OCA\Mcp\Modules\Forms\Presentation\DeleteFormMessages;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\Files\{File, Folder};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies safety frontiers of the actual deletion flow. */
final class DeleteFormFlowTest extends TestCase {
	public function testOwnSharedFormRequiresSeparateConfirmationAndDeletesUnderLock(): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$plan = $flow->preview(['form_id' => 5], 'alice');
		self::assertSame([7], $plan['publicLinkIds']);
		self::assertFalse($plan['trash']);
		self::assertSame([['questionId' => 51, 'text' => 'Question�', 'alreadyDeleted' => true]], $plan['questions']);
		self::assertStringNotContainsString('secret-link', json_encode($plan));
		$args = ['form_id' => 5, 'confirm' => true, 'plan_state' => $plan['plan_state']];
		self::assertTrue(json_decode($flow->handle($args, 'alice')['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $rig->calls);
		$result = $flow->handle($args + ['confirm_shared' => true], 'alice');
		self::assertTrue(json_decode($result['content'][0]['text'], true)['deleted']);
		self::assertSame([[5, true]], $rig->calls);
		self::assertFalse($rig->lockHeld);
	}

	public function testResponseAtTheFinalFrontierPreventsDeletion(): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$args = $this->confirmed($flow);
		$rig->respondAt = 4; // Preview, confirmed plan, locked plan, just before the call.
		try {
			$flow->handle($args, 'alice');
			self::fail('The final native count should block deletion');
		} catch (ToolFailure $e) {
			self::assertSame(DeleteFormMessages::responses(), $e->getMessage());
		}
		self::assertSame([], $rig->calls);
		self::assertFalse($rig->lockHeld);
	}

	public function testChangedSharedAudienceRequiresANewPlan(): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$args = $this->confirmed($flow);
		$rig->shares[0]['id'] = 8;
		try {
			$flow->handle($args, 'alice');
			self::fail('Expected a stale plan refusal');
		} catch (PlanChanged $e) {
			self::assertSame([8], $e->plan['publicLinkIds']);
		}
		self::assertSame([], $rig->calls);
	}

	public static function blockers(): iterable {
		yield 'empty current folder' => [Folder::class, '5 - Trial', false, false];
		yield 'old prefix folder' => [Folder::class, '5 - Old name', false, true];
		yield 'file at form folder path' => [File::class, '5 - Trial', false, false];
		yield 'registered upload outside Forms folder' => [File::class, 'Private file', true, false];
	}

	#[DataProvider('blockers')]
	public function testFilesBlockWithoutDisclosingNames(string $class, string $name, bool $registered, bool $afterPlan): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$args = $this->confirmed($flow);
		$node = $this->createStub($class);
		$node->method('getName')->willReturn($name);
		$node->method('getPath')->willReturn('/alice/files/' . $name);
		if ($registered) {
			$rig->uploadId = 37;
			$rig->matches[37] = [$node];
		} else {
			$rig->nodes = [$node];
		}
		try {
			$afterPlan ? $flow->handle($args, 'alice') : $flow->preview(['form_id' => 5], 'alice');
			self::fail('Expected an item in Files to block deletion');
		} catch (ToolFailure $e) {
			self::assertStringContainsString('Deletion would remove linked items in Files.', $e->getMessage());
			self::assertStringNotContainsString($name, $e->getMessage());
		}
		self::assertSame([], $rig->calls);
	}

	public function testUnverifiedNativeDeleteIsMarkedUncertain(): void {
		$rig = new DeleteFormHarness();
		$rig->partial = true;
		$flow = $this->flow($rig);
		try {
			$flow->handle($this->confirmed($flow), 'alice');
			self::fail('Expected uncertain native readback');
		} catch (UncertainWriteFailure $e) {
			self::assertSame(DeleteFormMessages::uncertain(), $e->getMessage());
			self::assertSame(0, $e->getCode());
		}
		self::assertSame([[5, true]], $rig->calls);
		self::assertFalse($rig->lockHeld);
	}

	private function confirmed(DeleteFormFlow $flow): array {
		$plan = $flow->preview(['form_id' => 5], 'alice');
		return ['form_id' => 5, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']];
	}

	private function flow(DeleteFormHarness $rig): DeleteFormFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
