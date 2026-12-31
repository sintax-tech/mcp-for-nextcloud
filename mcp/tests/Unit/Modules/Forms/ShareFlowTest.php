<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/ShareHarness.php';

use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Sharing preserves existing native flags and checks shared confirmation and policy at execution. */
final class ShareFlowTest extends TestCase {
	/** @return void Changing editable permissions cannot drop protected native permissions. */
	public function testPreservesResultsDeleteAndEmbedOnUpdate(): void {
		$rig = new ShareHarness();
		$rig->rows[11]['permissions'] = ['submit', 'results', 'results_delete', 'embed'];
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'results', 'edit']];
		$preview = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		$params = $args + ['confirm' => true, 'plan_state' => $preview['plan_state']];
		$refused = $flow->handle(ShareFlow::UPDATE, $params, 'alice');
		self::assertStringContainsString('requiresConfirmation', $refused['content'][0]['text']);
		self::assertSame([], $rig->calls);
		$reply = $flow->handle(ShareFlow::UPDATE, $params + ['confirm_shared' => true], 'alice');
		self::assertStringContainsString('"status": "applied"', $reply['content'][0]['text']);
		self::assertSame(['edit', 'embed', 'results', 'results_delete', 'submit'], $rig->rows[11]['permissions']);
		$this->expectExceptionMessage(ShareMessages::preserve());
		$flow->preview(ShareFlow::UPDATE, ['permissions' => ['submit']] + $args, 'alice');
	}

	/** @return void A form share cannot proceed when native linked folder protection becomes unavailable after preview. */
	public function testResultsCannotBypassTheUploadFolderOnConfirmation(): void {
		$rig = new ShareHarness();
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'results']];
		$preview = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		$rig->folderAllowed = false;
		try {
			$flow->handle(ShareFlow::UPDATE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $preview['plan_state']], 'alice');
			self::fail('Expected a protected upload folder refusal');
		} catch (ToolFailure $error) {
			self::assertSame(ShareMessages::uploads(), $error->getMessage());
		}
		self::assertSame([], $rig->calls);
	}

	/** @return void This surface cannot change a public link even when the owner knows its native ACL ID. */
	public function testUnshareCannotRemovePublicLinks(): void {
		$rig = new ShareHarness();
		$this->expectException(ToolFailure::class);
		$this->flow($rig)->preview(ShareFlow::REMOVE, ['form_id' => 1, 'share_id' => 13], 'alice');
	}

	/** @return iterable<string,array{string}> Disabled recipient and changed native group restriction. */
	public static function audienceRefusals(): iterable {
		yield 'disabled recipient' => [ShareMessages::recipient()];
		yield 'recipient outside allowed groups' => [ShareMessages::policy('group_members')];
	}

	/** @return void A previously admitted recipient can still lose ACL permissions. */
	#[DataProvider('audienceRefusals')]
	public function testReductionAfterAudienceBecomesForbidden(string $reason): void {
		$rig = new ShareHarness();
		$rig->rows[11]['permissions'] = ['results', 'submit'];
		$rig->fileId = 425;
		$rig->unlinkSpreadsheet = true;
		$rig->audienceDenial = $reason;
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit']];
		$plan = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		self::assertContains(ShareMessages::spreadsheet(), $plan['notes']);
		$rig->audienceAllowed = false;
		$result = $flow->handle(ShareFlow::UPDATE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('applied', $receipt['status']);
		self::assertContains(ShareMessages::spreadsheet(), $receipt['notes']);
		self::assertTrue($receipt['observed']['resultsSpreadsheetUnlinked']);
		self::assertStringNotContainsString('425', $result['content'][0]['text']);
		self::assertSame([[11, ['submit']]], $rig->calls);
	}

	/** @return void Reducing edit access while retaining results requires no new grant to the upload destination. */
	public function testReductionKeepingResultsAndExistingShareSkipsGrantChecks(): void {
		$rig = new ShareHarness();
		$rig->rows[11]['permissions'] = ['edit', 'results', 'submit'];
		$rig->folderAllowed = $rig->audienceAllowed = false;
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'results']];
		$plan = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		$result = $flow->handle(ShareFlow::UPDATE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertNotContains(ShareMessages::spreadsheet(), $plan['notes']);
		self::assertNotContains(ShareMessages::revoke(), $plan['notes']);
		self::assertStringNotContainsString('resultsSpreadsheetUnlinked', $result['content'][0]['text']);
		self::assertStringContainsString('"status": "applied"', $result['content'][0]['text']);
		self::assertSame([[11, ['results', 'submit']]], $rig->calls);
	}

	/** @return void A missing file share on an unchanged results ACL requires the grant checks again. */
	public function testReductionKeepingResultsChecksNewFolderExposureAndReadback(): void {
		$rig = new ShareHarness();
		$rig->rows[11]['permissions'] = ['edit', 'results', 'submit'];
		$rig->uploadShared = false;
		$rig->folderAllowed = false;
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'results']];
		try {
			$flow->preview(ShareFlow::UPDATE, $args, 'alice');
			self::fail('Expanding Files visibility must go through the folder gate');
		} catch (ToolFailure $error) {
			self::assertSame(ShareMessages::uploads(), $error->getMessage());
		}
		self::assertSame([], $rig->calls);

		$rig->folderAllowed = true;
		$plan = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		$rig->nativeUploadFails = true;
		try {
			$flow->handle(ShareFlow::UPDATE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('An unverified folder share cannot be reported as applied');
		} catch (UncertainWriteFailure $error) {
			self::assertSame(ShareMessages::uncertain(), $error->getMessage());
		}
		self::assertSame([[11, ['results', 'submit']]], $rig->calls);
	}

	/** @return iterable<string,array{string,array<string,mixed>}> Every sharing write with a change it can make. */
	public static function changes(): iterable {
		yield 'add' => [ShareFlow::ADD, ['form_id' => 1, 'recipient_type' => 'user', 'recipient_id' => 'dana', 'permissions' => ['submit']]];
		yield 'update' => [ShareFlow::UPDATE, ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'edit']]];
		yield 'remove' => [ShareFlow::REMOVE, ['form_id' => 1, 'share_id' => 11]];
		yield 'instance' => [ShareFlow::INSTANCE, ['form_id' => 1, 'permit_all_users' => true, 'show_to_all_users' => false]];
	}

	/**
	 * @param string $tool Sharing write.
	 * @param array<string,mixed> $args Its arguments.
	 * @return void A change made on a form that cannot be read afterwards may exist: it is never told as a refusal.
	 */
	#[DataProvider('changes')]
	public function testAChangeThatCannotBeReadBackIsUncertain(string $tool, array $args): void {
		$rig = new ShareHarness();
		$rig->closedAfterWrite = true;
		$flow = $this->flow($rig);
		$plan = $flow->preview($tool, $args, 'alice');
		try {
			$flow->handle($tool, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('An unread change cannot be reported');
		} catch (UncertainWriteFailure $error) {
			self::assertSame(ShareMessages::uncertain(), $error->getMessage());
			self::assertSame(WriteOutcome::Incomplete, (new WriteOutcomeReader())->failure($error));
		}
		self::assertCount(1, $rig->calls);
	}

	/** @return void Losing the verified Files share between preview and confirmation forces a new preflight. */
	public function testReductionRechecksFolderShareBeforeTheNativeCall(): void {
		$rig = new ShareHarness();
		$rig->rows[11]['permissions'] = ['edit', 'results', 'submit'];
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'share_id' => 11, 'permissions' => ['submit', 'results']];
		$plan = $flow->preview(ShareFlow::UPDATE, $args, 'alice');
		$rig->uploadShared = false;
		$rig->folderAllowed = false;
		try {
			$flow->handle(ShareFlow::UPDATE, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('The earlier folder share cannot authorize confirmation');
		} catch (ToolFailure $error) {
			self::assertSame(ShareMessages::uploads(), $error->getMessage());
		}
		self::assertSame([], $rig->calls);
	}

	/** @return void Removing instance discoverability keeps the participation flag subject to administrator rules. */
	public function testHidingAnInstanceFormStillRequiresAllowedParticipation(): void {
		$rig = new ShareHarness();
		$rig->access = ['permitAllUsers' => true, 'showToAllUsers' => true];
		$rig->audienceAllowed = false;
		$this->expectExceptionMessage(ShareMessages::instanceDenied());
		$this->flow($rig)->preview(ShareFlow::INSTANCE,
			['form_id' => 1, 'permit_all_users' => true, 'show_to_all_users' => false], 'alice');
	}

	/** @return void The Team route sends the exact chosen identity to the native ACL. */
	public function testTeamRecipientUsesTheNativeTeamShareType(): void {
		$rig = new ShareHarness();
		$flow = $this->flow($rig);
		$args = ['form_id' => 1, 'recipient_type' => 'team', 'recipient_id' => 'Team:Exact', 'permissions' => ['submit']];
		$plan = $flow->preview(ShareFlow::ADD, $args, 'alice');
		self::assertSame('team', $plan['after']['type']);
		$flow->handle(ShareFlow::ADD, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame('Team:Exact', $rig->rows[14]['shareWith']);
		self::assertSame(\OCP\Share\IShare::TYPE_CIRCLE, $rig->rows[14]['shareType']);
	}

	private function flow(ShareHarness $rig): ShareFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
