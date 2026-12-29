<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/ShareHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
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

	private function flow(ShareHarness $rig): ShareFlow {
		return $rig->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
	}
}
