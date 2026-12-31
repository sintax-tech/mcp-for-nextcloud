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
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;
use OCA\Mcp\Modules\Files\Reorganization\ReorganizationLimits;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Mcp\Tests\Unit\Tools\FakeMounts;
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

	/** Ways the native move could miss the check: the mounts were built again, or something else wrapped one meanwhile. @return iterable<string, array{\Closure(FakeMounts): void}> */
	public static function detours(): iterable {
		yield 'mounts built again' => [static fn (FakeMounts $mounts) => $mounts->rebuild()];
		yield 'mounts built again over other storages' => [static fn (FakeMounts $mounts) => $mounts->rebuild('#2')];
		yield 'another wrapper on top' => [static fn (FakeMounts $mounts) => $mounts->at('/alice/files/Destination')
			->wrapStorage(static fn (string $path, object $storage): Wrapper => new Wrapper(['storage' => $storage]))];
		yield 'a mount appeared inside' => [static function (FakeMounts $mounts): void {
			$mounts->nested = ['/alice/files/Documentos/received'];
		}];
	}

	/** @return iterable<string, array{\Closure(FakeMounts): void, string}> each detour in each hook where other code runs */
	public static function detoursByHook(): iterable {
		foreach (self::detours() as $name => [$detour]) {
			yield "$name, before the View starts" => [$detour, 'beforeRename'];
			yield "$name, in its signal" => [$detour, 'beforeDestination'];
		}
	}

	/** @dataProvider detoursByHook */
	public function testAMoveThatWouldNotReachTheCheckIsRefusedBeforeAnyEffect(\Closure $detour, string $hook): void {
		$this->tree->$hook = fn () => $detour($this->tree->mounts);
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::CLEAN));
		$this->assertSame([], $this->tree->mounts->calls, 'no storage was asked to move');
		$this->assertArrayHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
		// The View releases its shared lock through the mount it finds at the end, here another one: Nextcloud clears that one itself.
		$this->assertNotContains(-1, $this->tree->locking->locks, 'the lock of the operation is not left behind');
		$this->assertSame(0, $this->tree->mounts->listening(), 'no listener is left behind');
	}

	/** @return iterable<string, array{\Closure(FakeMounts): void}> what else a listener does while another one stops the event */
	public static function interruptions(): iterable {
		yield 'nothing else' => [static function (): void {
		}];
		yield 'mounts built again over other storages' => [static fn (FakeMounts $mounts) => $mounts->rebuild('#2')];
	}

	/** Any listener can stop `preWrite`, and Node::move goes on: the signal alone must then stop the move. @dataProvider interruptions */
	public function testAMoveWhosePreWriteEventIsStoppedIsRefusedBeforeAnyEffect(\Closure $also): void {
		$this->tree->mounts->events()->addListener('\OCP\Files::preWrite', static fn (\OCP\EventDispatcher\Event $event) => $event->stopPropagation());
		$this->tree->beforeRename = fn () => $also($this->tree->mounts);
		$promoted = [];
		$this->tree->beforeExclusive = static function (string $path) use (&$promoted): void {
			$promoted[] = $path;
		};
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::CLEAN));
		$this->assertSame([], $promoted, 'the signal stopped it, before the View asked for an exclusive lock');
		$this->assertSame([], $this->tree->mounts->calls, 'no storage was asked to move');
		$this->assertArrayHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
		$this->assertNotContains(-1, $this->tree->locking->locks);
		$this->assertNativeStorageRestored();
	}

	/** A slot connected during the move runs after the first check of the signal, and before the last one. */
	public function testAMountReplacedByALateSlotOfTheSignalIsRefused(): void {
		$late = new class($this->tree->mounts) {
			public function __construct(private FakeMounts $mounts) {
			}

			public function remap(): void {
				$this->mounts->rebuild('#2');
			}
		};
		$this->tree->beforeRename = static fn () => \OCP\Util::connectHook('OC_Filesystem', 'rename', $late, 'remap');
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::CLEAN));
		$this->assertSame([], $this->tree->mounts->calls);
	}

	/**
	 * Outside the guarantee: another app of the server, told of the move by a hook, ties with the last listener of the
	 * gate and remaps the mounts after its last slot. The move cannot be stopped there, and the receipt must not claim it.
	 */
	public function testAMoveThatMissedTheCheckIsNeverReportedAsMoved(): void {
		$this->tree->mounts->remapAfterTheGate($this->tree, ['/alice/files/Documentos', '/alice/files/Destination/Documentos']);
		$this->assertSame(ReorganizationMessages::moveUncertain(), $this->uncertain('files_move', self::CLEAN)->getMessage());
		$this->assertCount(1, $this->tree->mounts->calls, 'another storage moved it, out of reach of the check');
		$this->assertNotContains(-1, $this->tree->locking->locks);
	}

	/** Nextcloud may create the missing parent of a mount while it lists a folder, so a refused plan must not list it. */
	public function testAFolderWithAMountInsideIsRefusedWithoutListingIt(): void {
		foreach (['/alice/files/Documentos/missing/received', '/alice/files/Destination/Documentos/received'] as $nested) {
			$this->tree->mounts->nested = [$nested];
			$this->tree->listings = [];
			$this->assertSame(FolderMoveMessages::refused(), $this->refusal(fn () => $this->plan('files_move', self::CLEAN)));
			$this->assertSame([], $this->tree->listings, $nested);
		}
	}

	/** @return iterable<string, array{\Throwable}> */
	public static function listenerFailures(): iterable {
		yield 'locked' => [new \OCP\Lock\LockedException('private')];
		yield 'not permitted' => [new NotPermittedException('private')];
		yield 'forbidden' => [new \OCP\Files\ForbiddenException('private', false)];
		yield 'anything else' => [new \RuntimeException('private')];
	}

	/** @dataProvider listenerFailures */
	public function testAFailureAfterTheEffectMakesTheReceiptUncertain(\Throwable $failure): void {
		$this->tree->afterMove = static fn () => throw $failure;
		$this->assertSame(ReorganizationMessages::moveUncertain(), $this->uncertain('files_move', self::CLEAN)->getMessage());
		$this->assertNativeStorageRestored();
	}

	/** The storage failed and neither path can be read: the receipt may say neither that it moved nor that it did not. */
	public function testAFailedMoveThatCannotBeReadAfterwardsDoesNotSayThatTheFolderMoved(): void {
		$this->tree->mounts->onNative = function (): void {
			$this->tree->beforeGet = static fn () => throw new \RuntimeException('storage gone');
			throw new NotPermittedException('private');
		};
		$this->assertSame(ReorganizationMessages::moveUncertain(), $this->uncertain('files_move', self::CLEAN)->getMessage());
	}

	/** The storage failed and both paths still show the folder where it was: the failure is the answer. */
	public function testAFailedMoveThatChangedNothingKeepsItsOwnAnswer(): void {
		$this->tree->mounts->onNative = static fn () => throw new \RuntimeException('native failure');
		$this->expectExceptionMessage('native failure');
		$this->tool('files_move', self::CLEAN);
	}

	/** The path of the approved folder now holds another one, while the node read before the lock still shows the old content. */
	public function testAFolderReplacedAtTheSamePathBeforeTheLockStaysWhereItIs(): void {
		$this->tree->staleListings = true;
		$this->tree->beforeExclusive = function (): void {
			$this->tree->nodes['/alice/files/Aside'] = $this->tree->nodes['/alice/files/Empty'];
			unset($this->tree->nodes['/alice/files/Empty']);
			$this->tree->addFolder('/alice/files/Empty');
			$this->tagged[] = $this->tree->addFile('/alice/files/Empty/secret.md', 'x');
		};
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::EMPTY));
		$this->assertSame([], $this->tree->mounts->calls);
		$this->assertArrayHasKey('/alice/files/Empty/secret.md', $this->tree->nodes);
	}

	/** The same without anything excluded: the folder is still not the one of the plan. */
	public function testAnotherCleanFolderAtTheSamePathIsNotTheApprovedOne(): void {
		$this->tree->beforeExclusive = function (): void {
			unset($this->tree->nodes['/alice/files/Empty']);
			$this->tree->addFolder('/alice/files/Empty');
		};
		$this->assertSame(FolderMoveMessages::refused(), $this->failure('files_move', self::EMPTY));
		$this->assertSame([], $this->tree->mounts->calls);
	}

	public function testACleanFileThatArrivesBeforeTheLockIsNotWhatWasApproved(): void {
		$this->tree->beforeExclusive = fn () => $this->tree->addFile('/alice/files/Empty/late.md', 'x');
		$this->assertSame(FolderMoveMessages::changed(), $this->failure('files_move', self::EMPTY));
		$this->assertSame([], $this->tree->mounts->calls);
	}

	public function testExclusionTagsChangedBeforeTheLockStopTheMove(): void {
		$this->tree->beforeExclusive = function (): void {
			$this->hiddenConfig = '["999","1000"]';
		};
		$this->assertSame(FolderMoveMessages::changed(), $this->failure('files_move', self::CLEAN));
		$this->assertSame([], $this->tree->mounts->calls);
	}

	public function testAnApprovalGivenWhileTagsWereExcludedNeedsANewPlanWithoutThem(): void {
		$state = $this->stateOf('files_move', self::CLEAN);
		$this->configure('[]');
		try {
			$this->tool('files_move', self::CLEAN + ['plan_state' => $state]);
			$this->fail('The approved plan is not this one');
		} catch (PlanChanged $changed) {
			$this->assertArrayNotHasKey('plan_state', $changed->plan);
		}
		$this->assertSame([], $this->tree->ops);
	}

	/** The scan does not stop at the first excluded item. Within one call the caches of the policy change the work, so nothing promises this. */
	public function testTheRefusalTakesTheSameWorkWhereverTheExcludedItemIs(): void {
		foreach (['a', 'b', 'c'] as $folder) {
			for ($i = 0; $i < 3; $i++) {
				$this->tree->addFile("/alice/files/Documentos/$folder/$i.md", 'x');
			}
		}
		$work = [];
		foreach (['/Documentos/a/0.md', '/Documentos/b/1.md', '/Documentos/c/2.md', '/Documentos/a'] as $path) {
			$this->tagged = [];
			$this->tag($path);
			$this->tree->listings = [];
			$queries = 0;
			$this->beforeTagQuery = static function () use (&$queries): void {
				$queries++;
			};
			$this->assertSame(FolderMoveMessages::refused(), $this->refusal(fn () => $this->plan('files_move', self::CLEAN)));
			$work[$path] = [count($this->tree->listings), $queries];
		}
		$this->assertCount(1, array_unique($work, SORT_REGULAR), json_encode($work));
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

	public function testAFailureToReleaseTheTargetStillRemovesTheCheckFromTheMount(): void {
		$this->tree->throwOnMove['/alice/files/Documentos'] = new \RuntimeException('native failure');
		$this->tree->locking->failOn = ['release-x ' . $this->tree->lockKey('/alice/files/Destination/Documentos')];
		try {
			$this->tool('files_move', self::CLEAN);
			$this->fail('The native failure must surface');
		} catch (\RuntimeException $failure) {
			$this->assertSame('native failure', $failure->getMessage(), 'not the one of the lock');
		}
		$this->assertContains($this->tree->locking->failOn[0], $this->tree->locking->trace);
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
