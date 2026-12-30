<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationPlanText;
use OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits;

/** #94 for files_move_batch and files_undo_batch: the rule of a single move, item by item, checked whole before any effect. */
final class FolderMoveBatchExclusionTest extends FolderMoveExclusionTestCase {
	private const MOVES = ['moves' => [
		['from' => '/Empty', 'to' => '/New/Empty'],
		['from' => '/Documentos', 'to' => '/Destination/Documentos'],
	], 'mkdirs' => ['/New']];

	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFolder('/alice/files/Empty');
	}

	public function testCleanFoldersMoveAndComeBack(): void {
		$plan = $this->plan('files_move_batch', self::MOVES);
		$this->assertTrue($plan['ok']);
		$this->assertSame([['empty', 0], ['clean', 1]], $this->states($plan));
		$this->assertStringContainsString(FolderMoveMessages::found(1), implode("\n", ReorganizationPlanText::batch($plan)));
		$receipt = $this->json('files_move_batch', self::MOVES + ['plan_state' => $plan['plan_state']]);
		$this->assertCount(2, $receipt['moved']);
		$this->assertSame([['empty', 0], ['clean', 1]], $this->states($receipt));
		$this->assertSame(FolderMoveMessages::limit(), $receipt['folderCheckLimit']);

		$undo = ['batch_id' => $receipt['batch_id']];
		$plan = $this->plan('files_undo_batch', $undo);
		$this->assertTrue($plan['ok']);
		$this->assertStringContainsString(FolderMoveMessages::found(1), implode("\n", ReorganizationPlanText::undo($plan)));
		$back = $this->json('files_undo_batch', $undo + ['plan_state' => $plan['plan_state']]);
		$this->assertSame([2, ['/New']], [$back['undone'], $back['removed_dirs']]);
		$this->assertCount(2, $back['folderChecks']);
		$this->assertArrayHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
		$this->assertArrayHasKey('/alice/files/Empty', $this->tree->nodes);
		$this->assertNativeStorageRestored();
	}

	public function testTheCeilingCountsTheFoldersOfTheBatchTogether(): void {
		foreach (['Documentos', 'Empty'] as $folder) {
			for ($i = 0; $i < ReorganizationLimits::NODES / 2; $i++) {
				$this->tree->addFile("/alice/files/$folder/n$i", 'x');
			}
		}
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move_batch', self::MOVES));
		$this->assertSame([], $this->tree->ops);
	}

	public function testWithoutTheApprovedStateNothingRuns(): void {
		foreach ([null, 'other'] as $state) {
			try {
				$this->module->call('files_move_batch', $this->validated('files_move_batch', self::MOVES + ($state === null ? [] : ['plan_state' => $state])), 'alice');
				$this->fail('The approval is required');
			} catch (PlanChanged $changed) {
				$this->assertTrue($changed->plan['ok']);
			}
		}
		$this->assertSame([], $this->tree->ops);
	}

	public function testAnExcludedItemThatArrivesDuringTheRunStopsTheBatchAtThatFolder(): void {
		$this->tree->beforeExclusive = function (string $path): void {
			if ($path === '/alice/files/Documentos') {
				$this->tagged[] = $this->tree->addFile($path . '/late.md', 'x');
			}
		};
		$receipt = $this->json('files_move_batch', self::MOVES);
		$this->assertSame(['/Empty'], array_column($receipt['moved'], 'from'));
		$this->assertSame(['from' => '/Documentos', 'to' => '/Destination/Documentos', 'reason' => FolderMoveMessages::refused(), 'uncertain' => false], $receipt['failed']);
		$this->assertArrayHasKey('/alice/files/Documentos/late.md', $this->tree->nodes);
	}

	public function testATagAppliedDuringTheRunIsRecordedAsMovedAndUncertain(): void {
		$this->tree->afterMove = function (string $from): void {
			if ($from === '/alice/files/Documentos') {
				$this->tag('/Destination/Documentos/ata.md');
			}
		};
		$receipt = $this->json('files_move_batch', self::MOVES);
		$this->assertCount(2, $receipt['moved']);
		$this->assertSame([FolderMoveMessages::unconfirmed(), true], [$receipt['failed']['reason'], $receipt['failed']['uncertain']]);
	}

	public function testATagAppliedDuringTheUndoStopsItAfterTheFolderThatWentBack(): void {
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tree->afterMove = fn () => $this->tag('/Documentos/ata.md');
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$this->assertSame(1, $out['undone']);
		$this->assertSame(FolderMoveMessages::unconfirmed(), $out['conflicts'][0]['reason']);
		$this->assertCount(1, $this->batches->find($id, 'alice')->moves);
	}

	/** @param array<string, mixed> $answer plan or receipt @return list<array{string, int}> state and items of each checked folder */
	private function states(array $answer): array {
		return array_map(static fn (array $check): array => [$check['state'], $check['items']], $answer['folderChecks']);
	}
}
