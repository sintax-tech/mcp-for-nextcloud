<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\NotPermittedException;

/** #94: with an exclusion tag configured, a folder changes directory only after its content is proved. */
final class FolderMoveExclusionTest extends FolderMoveExclusionTestCase {
	private const EMPTY = ['from' => '/Empty', 'to' => '/Destination/Empty'];
	private const CLEAN = ['from' => '/Documentos', 'to' => '/Destination/Documentos'];

	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFolder('/alice/files/Empty');
	}

	public function testAnEmptyFolderChangesDirectory(): void {
		$plan = $this->plan('files_move', self::EMPTY);
		$this->assertSame(['state' => 'empty', 'items' => 0], array_intersect_key($plan['folderCheck'], ['state' => 1, 'items' => 1]));
		$receipt = $this->json('files_move', self::EMPTY + ['plan_state' => $plan['plan_state']]);
		$this->assertArrayHasKey('/alice/files/Destination/Empty', $this->tree->nodes);
		$this->assertArrayNotHasKey('/alice/files/Empty', $this->tree->nodes);
		$this->assertSame('empty', $receipt['folderCheck']['state']);
		$this->assertStringContainsString(FolderMoveMessages::limit(), $receipt['folderCheck']['message']);
		$this->assertNativeStorageRestored();
	}

	public function testACleanFolderChangesDirectoryAndSaysHowManyItemsWereChecked(): void {
		$this->tree->addFile('/alice/files/Documentos/sub/deep.md', 'x');
		$plan = $this->plan('files_move', self::CLEAN);
		$this->assertSame('clean', $plan['folderCheck']['state']);
		$this->assertSame(3, $plan['folderCheck']['items']);
		$this->assertStringContainsString($plan['folderCheck']['message'], implode("\n", \OCA\Mcp\Modules\Files\Presentation\ReorganizationPlanText::move($plan)));
		$this->assertSame(3, $this->json('files_move', self::CLEAN)['folderCheck']['items']);
		$this->assertArrayHasKey('/alice/files/Destination/Documentos/sub/deep.md', $this->tree->nodes);
		$this->assertSame(['rename alice/files/Documentos alice/files/Destination/Documentos'], $this->tree->mounts->calls);
	}

	/** @return iterable<string, array{\Closure(self): void}> */
	public static function unprovable(): iterable {
		yield 'excluded descendant' => [static function (self $test): void {
			$test->tree->addFile('/alice/files/Documentos/sub/secret.md', 'x');
			$test->tag('/Documentos/sub/secret.md');
		}];
		yield 'excluded folder inside' => [static function (self $test): void {
			$test->tree->addFolder('/alice/files/Documentos/sub');
			$test->tag('/Documentos/sub');
		}];
		yield 'unreadable item' => [static function (self $test): void {
			$test->tree->addFile('/alice/files/Documentos/x.md', 'x', flags: ['readable' => false]);
		}];
		yield 'too many items' => [static function (self $test): void {
			for ($i = 0; $i < ReorganizationLimits::NODES; $i++) {
				$test->tree->addFile('/alice/files/Documentos/n' . $i, 'x');
			}
		}];
		yield 'another mount inside' => [static function (self $test): void {
			$test->tree->mounts->nested = ['/alice/files/Documentos/received'];
		}];
		yield 'the folder is a mount' => [static function (self $test): void {
			$test->tree->mounts->roots = ['/alice/files/Documentos'];
		}];
		yield 'storage that filters its listing' => [static function (self $test): void {
			$test->tree->mounts->filtered = true;
		}];
		yield 'listing fails' => [static function (self $test): void {
			$test->tree->beforeListing = static fn () => throw new NotPermittedException();
		}];
	}

	/** One answer for every cause, in the plan and in the confirmed call, for one move and for a batch. @dataProvider unprovable */
	public function testAFolderThatCannotBeProvedStaysWithTheSameAnswer(\Closure $arrange): void {
		$arrange($this);
		$this->assertRefusedEverywhere(FolderMoveMessages::refused());
	}

	public function testAnExcludedFolderStaysIndistinguishableFromAMissingOne(): void {
		$this->tag('/Documentos');
		foreach (['plan', 'tool'] as $call) {
			$this->assertSame(CommonMessages::notFound(), $this->refusal(fn () => $this->$call('files_move', self::CLEAN)));
		}
		$this->assertSame([], $this->tree->listings, 'nothing is listed for a hidden folder');
	}

	public function testATagAppliedBetweenPlanAndConfirmKeepsTheFolder(): void {
		$state = $this->stateOf('files_move', self::CLEAN);
		$this->tag('/Documentos/ata.md');
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::CLEAN + ['plan_state' => $state]));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAConfirmationWithoutTheStateOfThePlanShowsANewPlan(): void {
		foreach ([null, 'other'] as $state) {
			try {
				$this->module->call('files_move', $this->validated('files_move', self::EMPTY + ($state === null ? [] : ['plan_state' => $state])), 'alice');
				$this->fail('The approval is required');
			} catch (PlanChanged $changed) {
				$this->assertSame(FolderMoveMessages::planChanged(), $changed->plan['warnings'][0]['message']);
			}
		}
		$this->assertSame([], $this->tree->ops);
	}

	public function testAnEmptyFolderThatReceivedAFileNeedsANewPlan(): void {
		$state = $this->stateOf('files_move', self::EMPTY);
		$this->tree->addFile('/alice/files/Empty/new.md', 'x');
		$this->expectException(PlanChanged::class);
		$this->tool('files_move', self::EMPTY + ['plan_state' => $state]);
	}

	/** The gap of a check in the `rename` signal: a child created and finished right before the exclusive lock. */
	public function testAnExcludedItemCreatedBeforeTheExclusiveLockStopsTheMove(): void {
		$this->tree->beforeExclusive = function (): void {
			$this->tree->addFile('/alice/files/Empty/late.md', 'x');
			$this->tagged[] = $this->tree->nodes['/alice/files/Empty/late.md']['id'];
		};
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::EMPTY));
		$this->assertArrayHasKey('/alice/files/Empty/late.md', $this->tree->nodes);
		$this->assertSame([], $this->tree->mounts->calls, 'the storage was never asked to move');
		$this->assertNativeStorageRestored();
	}

	public function testTheDefinitiveCheckRunsWhileTheSourceIsLockedExclusively(): void {
		$held = [];
		$this->tree->beforeListing = function (string $path) use (&$held): void {
			$held[] = $this->tree->locking->locks[$this->tree->lockKey('/alice/files/Empty')] ?? 0;
		};
		$state = $this->stateOf('files_move', self::EMPTY);
		$held = [];
		$this->json('files_move', self::EMPTY + ['plan_state' => $state]);
		$this->assertContains(1, $held, 'the check before the move holds a shared lock');
		$this->assertContains(-1, $held, 'the definitive one holds the exclusive lock');
	}

	public function testATagAppliedDuringTheMoveMakesTheReceiptUncertainAndUndoesNothing(): void {
		$this->tree->afterMove = fn () => $this->tag('/Destination/Documentos/ata.md');
		$failure = $this->uncertain('files_move', self::CLEAN);
		$this->assertSame(FolderMoveMessages::unconfirmed(), $failure->getMessage());
		$this->assertArrayHasKey('/alice/files/Destination/Documentos/ata.md', $this->tree->nodes);
		$this->assertArrayNotHasKey('/alice/files/Documentos', $this->tree->nodes);
	}

	/** A move between storages may give an item a new id, so a tag put on the old one is found by that id. */
	public function testATagLeftOnTheIdBeforeTheMoveMakesTheReceiptUncertain(): void {
		$this->tree->afterMove = function (): void {
			$node = &$this->tree->nodes['/alice/files/Destination/Documentos/ata.md'];
			$this->tagged[] = $node['id'];
			$node['id'] = 9001;
		};
		$this->assertSame(FolderMoveMessages::unconfirmed(), $this->uncertain('files_move', self::CLEAN)->getMessage());
	}

	public function testAnItemMissingAfterTheMoveMakesTheReceiptUncertain(): void {
		$this->tree->afterMove = function (): void {
			unset($this->tree->nodes['/alice/files/Destination/Documentos/ata.md']);
		};
		$this->assertSame(FolderMoveMessages::unconfirmed(), $this->uncertain('files_move', self::CLEAN)->getMessage());
	}

	public function testAMoveThatNeverReachesTheCheckIsUncertain(): void {
		$this->tree->mounts->bypass = true;
		$this->assertSame(FolderMoveMessages::unconfirmed(), $this->uncertain('files_move', self::CLEAN)->getMessage());
		$this->assertNativeStorageRestored();
	}

	public function testAMountThatCannotBeWrappedRefusesBeforeTheMove(): void {
		$this->tree->mounts->ignoreWrap = true;
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::CLEAN));
		$this->assertSame([], $this->tree->ops);
	}

	public function testANativeFailureStillRemovesTheCheckFromTheMount(): void {
		$this->tree->throwOnMove['/alice/files/Documentos'] = new \RuntimeException('native failure');
		try {
			$this->tool('files_move', self::CLEAN);
			$this->fail('The native failure must surface');
		} catch (\RuntimeException $failure) {
			$this->assertSame('native failure', $failure->getMessage());
		}
		$this->assertNativeStorageRestored();
	}

	public function testARenameInPlaceAndASingleFileNeedNoCheck(): void {
		foreach ([['from' => '/Documentos', 'to' => '/Renamed'], ['from' => '/Renamed/ata.md', 'to' => '/Destination/ata.md']] as $move) {
			$plan = $this->plan('files_move', $move);
			$this->assertArrayNotHasKey('folderCheck', $plan);
			$this->assertArrayNotHasKey('plan_state', $plan);
			$this->assertArrayNotHasKey('folderCheck', $this->json('files_move', $move));
		}
	}

	public function testWithoutExclusionsNothingIsAddedToThePlanOrTheReceipt(): void {
		$this->configure('[]');
		foreach ([$this->plan('files_move', self::CLEAN), $this->json('files_move', self::CLEAN)] as $answer) {
			$this->assertSame([], array_intersect_key($answer, ['folderCheck' => 1, 'plan_state' => 1]));
		}
	}

	private function assertRefusedEverywhere(string $message): void {
		foreach ([['files_move', self::CLEAN], ['files_move_batch', ['moves' => [['from' => '/Empty', 'to' => '/Destination/Empty'], self::CLEAN], 'mkdirs' => ['/New']]]] as [$name, $arguments]) {
			foreach (['plan', 'tool'] as $call) {
				$this->assertSame($message, $this->refusal(fn () => $this->$call($name, $arguments)), "$name $call");
			}
		}
		$this->assertSame([], $this->tree->ops, 'a batch creates and moves nothing');
		$this->assertSame([], $this->batches->rows);
	}

	private function refusal(\Closure $call): string {
		try {
			$call();
		} catch (ToolFailure $failure) {
			return $failure->getMessage();
		}
		$this->fail('The move must be refused');
	}

	private function uncertain(string $name, array $arguments): UncertainWriteFailure {
		try {
			$this->tool($name, $arguments);
		} catch (UncertainWriteFailure $failure) {
			return $failure;
		}
		$this->fail('The receipt must be uncertain');
	}
}
