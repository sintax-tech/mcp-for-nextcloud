<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationPlanText;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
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

	/** A server app that remaps the mounts inside a hook is outside the guarantee, but the receipt must not claim the move. */
	public function testAMoveThatMissedTheCheckIsUncertainInTheRunAndInTheUndo(): void {
		$ends = ['/alice/files/Documentos', '/alice/files/Destination/Documentos'];
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tree->mounts->remapAfterTheGate($this->tree, $ends);
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$this->assertSame([0, ReorganizationMessages::undoUncertain(), true], [$out['undone'], $out['conflicts'][0]['reason'], $out['conflicts'][0]['uncertain']]);

		$this->setUp();
		$this->tree->mounts->remapAfterTheGate($this->tree, $ends);
		$receipt = $this->json('files_move_batch', self::MOVES);
		$this->assertNotContains('/Documentos', array_column($receipt['moved'], 'from'));
		$this->assertSame([ReorganizationMessages::moveUncertain(), true], [$receipt['failed']['reason'], $receipt['failed']['uncertain']]);
	}

	public function testATagAppliedDuringTheUndoStopsItAfterTheFolderThatWentBack(): void {
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tree->afterMove = fn () => $this->tag('/Documentos/ata.md');
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$this->assertSame(1, $out['undone']);
		$this->assertSame(FolderMoveMessages::unconfirmed(), $out['conflicts'][0]['reason']);
		$this->assertCount(1, $this->batches->find($id, 'alice')->moves);
	}

	/** The run asks for one approval, so what the locked check of a folder read is no longer there for the next one. */
	public function testTheCeilingAlsoCountsTheFoldersTogetherUnderTheLock(): void {
		$this->tree->addFile('/alice/files/Empty/one.md', 'x');
		$this->tree->addFile('/alice/files/Documentos/two.md', 'x');
		$context = FilesCatalogWiring::of($this->module)->named('reorganization')->copyMoveContext();
		$root = $this->tree->rootFolder();
		$approval = $context->folderMoves->approved(array_map(fn (string $path): array => ['id' => $this->tree->nodes[$path]['id'], 'state' => 'clean'],
			['/alice/files/Empty', '/alice/files/Documentos']));
		$approval->spend(ReorganizationLimits::NODES - 2);
		$move = static function (string $name) use ($context, $root, $approval): void {
			$node = $root->get($name);
			$context->moveTo($root, $node, "/Destination/$name", $context->folderMove($root, $node, "/Destination/$name", $approval));
		};
		$move('Empty');
		$this->assertSame(1, $approval->left());
		try {
			$move('Documentos');
			$this->fail('Two items do not fit in what is left');
		} catch (FolderMoveRefused $refused) {
			$this->assertSame(FolderMoveMessages::refused(), $refused->getMessage());
		}
		$this->assertArrayHasKey('/alice/files/Documentos/two.md', $this->tree->nodes);
	}

	public function testTheRefusalOfABatchReadsEveryFolderWhereverTheExcludedItemIs(): void {
		$this->tree->addFile('/alice/files/Empty/one.md', 'x');
		$listings = [];
		foreach (['/Empty/one.md', '/Documentos/ata.md'] as $path) {
			$this->tagged = [];
			$this->tag($path);
			$this->tree->listings = [];
			$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move_batch', self::MOVES));
			$listings[] = $this->tree->listings;
		}
		$this->assertSame($listings[0], $listings[1]);
	}

	/** The folder went back, but Nextcloud failed before it could say so, whatever the type of that failure. */
	#[\PHPUnit\Framework\Attributes\DataProviderExternal(FolderMoveExclusionTest::class, 'listenerFailures')]
	public function testAnUndoWhoseEffectIsNotKnownIsNeverTriedAgain(\Throwable $failure): void {
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tree->afterMove = static fn () => throw $failure;
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$item = ['from' => '/Documentos', 'to' => '/Destination/Documentos'];
		$this->assertSame([0, true, [$item]], [$out['undone'], $out['partial'], $out['uncertain']]);
		$this->assertSame($item + ['reason' => ReorganizationMessages::undoUncertain(), 'uncertain' => true], $out['conflicts'][0]);
		$this->assertSame(['/Empty'], array_column($this->batches->find($id, 'alice')->pending()->moves, 'from'));

		$this->tree->afterMove = null;
		$plan = $this->plan('files_undo_batch', ['batch_id' => $id]);
		$this->assertSame([true, 1, [$item]], [$plan['ok'], $plan['count'], $plan['uncertain']]);
		$this->assertStringContainsString('/Destination/Documentos', implode("\n", ReorganizationPlanText::undo($plan)));
		$this->tree->ops = [];
		$again = $this->json('files_undo_batch', ['batch_id' => $id, 'plan_state' => $plan['plan_state']]);
		$this->assertSame([1, [$item]], [$again['undone'], $again['uncertain']]);
		$this->assertSame([], preg_grep('/Documentos/', $this->tree->ops), 'the uncertain item is left alone');
	}

	/** @param \Throwable $failure thrown before the storage was asked, so both paths still show the item where it was */
	#[\PHPUnit\Framework\Attributes\DataProviderExternal(FolderMoveExclusionTest::class, 'listenerFailures')]
	public function testAnUndoThatChangedNothingStaysPending(\Throwable $failure): void {
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tree->throwOnMove['/alice/files/Destination/Documentos'] = $failure;
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$this->assertArrayNotHasKey('uncertain', $out);
		$this->assertCount(2, $this->batches->find($id, 'alice')->pending()->moves);
	}

	#[\PHPUnit\Framework\Attributes\DataProviderExternal(FolderMoveExclusionTest::class, 'listenerFailures')]
	public function testABatchTellsAFailureAfterTheEffectFromOneBeforeIt(\Throwable $failure): void {
		$this->tree->throwOnMove['/alice/files/Empty'] = $failure;
		$this->assertFalse($this->json('files_move_batch', self::MOVES)['failed']['uncertain']);
		$this->tree->throwOnMove = [];
		$this->tree->afterMove = static fn () => throw $failure;
		$failed = $this->json('files_move_batch', self::MOVES)['failed'];
		$this->assertSame([ReorganizationMessages::moveUncertain(), true], [$failed['reason'], $failed['uncertain']]);
	}

	/** Its conflict answers, whatever is inside: the content is only proved for a folder that may go back. */
	public function testAFolderWhoseWayBackIsNotAllowedIsNotProved(): void {
		$id = $this->json('files_move_batch', self::MOVES)['batch_id'];
		$this->tag('/Destination/Documentos/ata.md');
		$this->tree->addFolder('/alice/files/Documentos');
		$out = $this->json('files_undo_batch', ['batch_id' => $id]);
		$this->assertSame([0, ['/Documentos']], [$out['undone'], array_column($out['conflicts'], 'from')]);
	}

	/** @param array<string, mixed> $answer plan or receipt @return list<array{string, int}> state and items of each checked folder */
	private function states(array $answer): array {
		return array_map(static fn (array $check): array => [$check['state'], $check['items']], $answer['folderChecks']);
	}
}
