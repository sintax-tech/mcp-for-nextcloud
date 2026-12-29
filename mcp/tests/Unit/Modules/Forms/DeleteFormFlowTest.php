<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/DeleteFormHarness.php';

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanCardRows, PlanChanged, PlanState, PlanText};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Deletion\DeleteFormFlow;
use OCA\Mcp\Modules\Forms\Presentation\{DeleteFormMessages, DeleteFormPlan, StructureMessages};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCP\Share\IShare;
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
		self::assertSame([['questionId' => 51, 'alreadyDeleted' => true, 'text' => 'Question�', 'inexact' => true]], $plan['questions']);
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

	public static function deniedPreviews(): iterable {
		yield 'native owner' => ['ownerId', 'bob', DeleteFormMessages::refused()];
		yield 'native entity id' => ['wrongIdentity', true, DeleteFormMessages::refused()];
		yield 'open state' => ['state', 0, DeleteFormMessages::state()];
		yield 'missing delete grant' => ['canDelete', false, DeleteFormMessages::refused()];
		yield 'different session' => ['sessionUser', 'bob', DeleteFormMessages::refused()];
		yield 'Guests blocks Forms' => ['guestAllows', false, DeleteFormMessages::refused()];
		yield 'unpinned native release' => ['version', '5.5.1', DeleteFormMessages::unavailable()];
		yield 'unresolved upload ID' => ['uploadId', 8, DeleteFormMessages::filesUnknown()];
		yield 'too many questions' => ['questionCount', 201, DeleteFormMessages::limit()];
	}

	#[DataProvider('deniedPreviews')]
	public function testRealNativeOpenAndPreviewFailClosed(string $field, mixed $value, string $message): void {
		$rig = new DeleteFormHarness();
		if (in_array($field, ['ownerId', 'state'], true)) {
			$rig->header[$field] = $value;
		} else {
			$rig->$field = $value;
		}
		$this->refused(fn () => $this->flow($rig)->preview(['form_id' => 5], 'alice'), $message);
		self::assertSame([], $rig->calls);
	}

	public function testForeignEditLockBlocksTheOwner(): void {
		$rig = new DeleteFormHarness();
		$rig->header['lockedBy'] = 'bob';
		$rig->header['lockedUntil'] = PHP_INT_MAX;
		$this->refused(fn () => $this->flow($rig)->preview(['form_id' => 5], 'alice'), StructureMessages::locked());
	}

	public static function finalBoundaries(): iterable {
		yield 'reopen resolves current grant' => ['denyAtOpen', 4, DeleteFormMessages::refused()];
		yield 'fresh state must still be closed' => ['closeAccessAtRead', 4, DeleteFormMessages::state()];
		yield 'locking unavailable' => ['lockingEnabled', false, DeleteFormMessages::filesUnknown()];
		yield 'locking busy' => ['lockBusy', true, DeleteFormMessages::filesUnknown()];
		yield 'file detected during final recheck' => ['addNodeAtListing', 4, DeleteFormMessages::linkedNodes([], true)];
	}

	#[DataProvider('finalBoundaries')]
	public function testConfirmedDeletionChecksTheFinalFrontier(string $field, mixed $value, string $message): void {
		$rig = new DeleteFormHarness();
		$rig->$field = $value;
		$rig->lateNode = $this->file('5 - created during confirmation', true);
		$flow = $this->flow($rig);
		$args = $this->confirmed($flow);
		$this->refused(fn () => $flow->handle($args, 'alice'), $message);
		self::assertSame([], $rig->calls);
		self::assertFalse($rig->lockHeld);
	}

	public function testPrefixNeedsSeparatorAndEveryRegisteredUploadMustBeChecked(): void {
		$rig = new DeleteFormHarness();
		$rig->nodes = [$this->file('50 - Another form', true)];
		$flow = $this->flow($rig);
		self::assertSame(5, $flow->preview(['form_id' => 5], 'alice')['formId']);
		$rig->uploadId = 8;
		$rig->uploadCount = 201;
		$rig->matches[8] = [$this->file('Linked outside Forms', true)];
		$this->refused(fn () => $flow->preview(['form_id' => 5], 'alice'), DeleteFormMessages::filesUnknown());
	}

	public function testPlanLimitsSharesAndRenderedBytes(): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$rig->shares = array_fill(0, 201, $rig->shares[0]);
		$this->refused(fn () => $flow->preview(['form_id' => 5], 'alice'), DeleteFormMessages::limit());
		$rig->shares = [];
		$rig->questionCount = 80;
		$rig->questionSize = 1000;
		$this->refused(fn () => $flow->preview(['form_id' => 5], 'alice'), DeleteFormMessages::limit());
	}

	public static function disclosure(): iterable {
		yield 'read grant and visible' => [true, true, false, true];
		yield 'no read grant' => [false, true, false, false];
		yield 'Guests blocks Files' => [true, true, false, false, false];
		yield 'file is unreadable' => [true, false, false, false];
		yield 'effective protection hides node' => [true, true, true, false];
	}

	#[DataProvider('disclosure')]
	public function testPathDisclosureRequiresReadGrantNativeReadAndProtection(bool $grant, bool $readable, bool $hidden, bool $show, bool $guestAllowsFiles = true): void {
		$rig = new DeleteFormHarness();
		$rig->canReadFiles = $grant;
		$rig->guestAllowsFiles = $guestAllowsFiles;
		$rig->hidden = $hidden;
		$rig->nodes = [$this->file('5 - Visible subject', $readable)];
		$this->refused(fn () => $this->flow($rig)->preview(['form_id' => 5], 'alice'),
			DeleteFormMessages::linkedNodes($show ? ['5 - Visible subject'] : [], !$show));
	}

	public function testDirectAclAndInstanceAccessIndependentlyRequireConfirmation(): void {
		foreach ([false, true] as $instance) {
			$rig = new DeleteFormHarness();
			$rig->shares = $instance ? [] : [['id' => 7, 'shareType' => IShare::TYPE_CIRCLE, 'shareWith' => 'lost-team',
				'displayName' => '', 'permissions' => ['submit']]];
			$rig->header['access'] = ['permitAllUsers' => $instance];
			$flow = $this->flow($rig);
			$plan = $flow->preview(['form_id' => 5], 'alice');
			if (!$instance) {
				self::assertStringContainsString('Team no longer exists (share \#7)', DeleteFormPlan::render($plan));
			}
			$args = ['form_id' => 5, 'confirm' => true, 'plan_state' => $plan['plan_state']];
			self::assertTrue(json_decode($flow->handle($args, 'alice')['content'][0]['text'], true)['requiresConfirmation']);
			self::assertSame([], $rig->calls);
		}
	}

	public function testStrictConfirmationAndRequiredToken(): void {
		$rig = new DeleteFormHarness();
		$flow = $this->flow($rig);
		$args = $this->confirmed($flow);
		$this->refused(fn () => $flow->handle(['confirm' => 'true'] + $args, 'alice'), DeleteFormMessages::refused());
		unset($args['plan_state']);
		$this->expectException(ArgumentValidationException::class);
		$flow->handle($args, 'alice');
	}

	public function testNativeExceptionGivesAnUncertainOutcome(): void {
		$rig = new DeleteFormHarness();
		$rig->throwsOnDelete = true;
		$flow = $this->flow($rig);
		try {
			$flow->handle($this->confirmed($flow), 'alice');
			self::fail('Expected an uncertain attempt');
		} catch (UncertainWriteFailure $e) {
			self::assertSame(DeleteFormMessages::uncertain(), $e->getMessage());
		}
		self::assertSame([[5, true]], $rig->calls);
		self::assertFalse($rig->lockHeld);
	}

	public function testCardOffersExactDeletionTargetAndMarksCutTitle(): void {
		$rig = new DeleteFormHarness();
		$rig->questionCount = 0;
		$flow = $this->flow($rig);
		foreach (['Trial' => false, str_repeat('A', 1201) => true] as $title => $inexact) {
			$rig->header['title'] = $title;
			$plan = $flow->preview(['form_id' => 5], 'alice');
			$body = PlanText::forCard(fn (): string => DeleteFormPlan::render($plan));
			$card = PlanCard::make('plan', 'Delete form', PlanCardRows::body($body, DeleteFormFlow::TOOL));
			self::assertSame('target', $card['rows'][0]['kind']);
			self::assertSame($inexact, $card['replyInChat'] ?? false);
			if (!$inexact) {
				self::assertSame('Form #5: **Trial**', $card['rows'][0]['text']);
			}
		}
	}

	public function testCardIdentifiesTargetAndMarksFlattenedAndCutValues(): void {
		$rig = new DeleteFormHarness();
		$rig->header['title'] = "Trial
Name";
		$rig->questionSize = 1201;
		$plan = $this->flow($rig)->preview(['form_id' => 5], 'alice');
		$body = PlanText::forCard(fn (): string => DeleteFormPlan::render($plan));
		$rows = iterator_to_array(PlanCardRows::body($body, DeleteFormFlow::TOOL));
		self::assertSame('target', $rows[0]['kind']);
		self::assertSame('Form #5: Trial Name', $rows[0]['text']);
		self::assertArrayHasKey(PlanText::ITEM, $rows[0]);
		self::assertArrayHasKey(PlanText::INEXACT, $rows[0]);
		self::assertCount(2, array_filter($rows, static fn (array $row): bool => array_key_exists(PlanText::INEXACT, $row)));
		self::assertStringContainsString("- State: Closed

", DeleteFormPlan::render($plan));
	}

	private function file(string $name, bool $readable): File {
		$file = $this->createStub(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/alice/files/' . $name);
		$file->method('isReadable')->willReturn($readable);
		return $file;
	}

	private function refused(callable $call, string $message): void {
		try {
			$call();
			self::fail('Expected refusal before native deletion');
		} catch (ToolFailure $e) {
			self::assertSame($message, $e->getMessage());
		}
	}

	private function confirmed(DeleteFormFlow $flow): array {
		$plan = $flow->preview(['form_id' => 5], 'alice');
		return ['form_id' => 5, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']];
	}

	private function flow(DeleteFormHarness $rig): DeleteFormFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
