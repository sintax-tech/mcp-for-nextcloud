<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Exclusion;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Integration\ExclusiveFolderMove;
use OCA\Mcp\Modules\Files\Integration\ExclusiveMoveWrapper;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * D7 (real, #94): with an exclusion tag configured, a folder changes directory when everything inside it is checked
 * under the native exclusive lock and nothing is excluded. The first half calls the tools over HTTP. The second half
 * runs the same move inside this process, where a real core event or the check itself can act at a known point.
 */
final class FolderMoveTest extends ExclusionTestCase {
	/** @param string $arena place of the folders @return McpClient alice, with an excluded item elsewhere and a destination folder */
	private function scene(string $arena = 'home'): McpClient {
		$this->makeFile($arena, 'locked/x.txt', 'excluded elsewhere');
		$this->tag($this->node(self::ALICE, $this->path($arena, 'locked')));
		$this->makeFolder($arena, 'elsewhere');
		$this->exclude();
		return $this->mcp();
	}

	/** @param string $name folder below the run folder @param string $arena place @return array{from:string, to:string} move into `elsewhere` */
	private function away(string $name, string $arena = 'home'): array {
		return ['from' => $this->path($arena, $name), 'to' => $this->path($arena, 'elsewhere', $name)];
	}

	/** @param McpClient $client caller @param string $tool tool @param array<string, mixed> $arguments call @return array{0:array<string, mixed>, 1:string} plan and its state */
	private function plan(McpClient $client, string $tool, array $arguments): array {
		$plan = $client->tool($tool, $arguments);
		$this->assertTrue($plan->ok(), "$tool plan: " . $plan->describe());
		$state = $plan->structured()['plan_state'] ?? null;
		$this->assertIsString($state, 'the plan carries its state: ' . $plan->describe());
		return [$plan->structured(), $state];
	}

	/** @param ToolReply $reply answer @param string $label what was called */
	private function assertKept(ToolReply $reply, string $label): void {
		$this->assertTrue($reply->isError(), "$label must be refused: " . $reply->describe());
		$this->assertStringContainsString(FolderMoveMessages::refused(), $reply->text(), $label);
	}

	/** @param string $path user-relative path @param string $content expected bytes */
	private function assertFile(string $path, string $content): void {
		$node = $this->node(self::ALICE, $path);
		$this->assertInstanceOf(File::class, $node);
		$this->assertSame($content, $node->getContent());
	}

	/** @return array<string, array{string}> places whose whole content one user can list */
	public static function places(): array {
		return ['home' => ['home'], 'Team folder without advanced permissions' => ['groupfolder'], 'external storage' => ['external']];
	}

	#[DataProvider('places')]
	public function testAnEmptyAndACleanFolderChangeDirectory(string $arena): void {
		$alice = $this->scene($arena);
		$this->makeFolder($arena, 'empty');
		$this->makeFile($arena, 'clean/inner.txt', 'inside');
		$this->makeFile($arena, 'clean/sub/deep.txt', 'deep');
		foreach (['empty' => 0, 'clean' => 3] as $name => $items) {
			$move = $this->away($name, $arena);
			[$plan, $state] = $this->plan($alice, 'files_move', $move);
			$this->assertSame([$name, $items], [$plan['folderCheck']['state'], $plan['folderCheck']['items']]);
			$done = $alice->write('files_move', $move + ['plan_state' => $state]);
			$this->assertTrue($done->ok(), "moving the $name folder: " . $done->describe());
			$receipt = $done->json();
			$this->assertSame([$name, $items, true], [$receipt['folderCheck']['state'], $receipt['folderCheck']['items'], $receipt['idPreserved']]);
			$this->assertFalse($this->exists(self::ALICE, $move['from']));
			$this->assertTrue($this->exists(self::ALICE, $move['to']));
		}
		$this->assertFile($this->path($arena, 'elsewhere', 'clean', 'sub', 'deep.txt'), 'deep');
	}

	public function testACleanFolderCrossesToATeamFolder(): void {
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(self::ALICE, 'files', 'move_across', true);
		$this->later(static fn () => $policy->setGrant(self::ALICE, 'files', 'move_across', false));
		$alice = $this->scene();
		$this->makeFile('home', 'clean/inner.txt', 'inside');
		$this->makeFolder('groupfolder', 'team');
		$move = ['from' => $this->path('home', 'clean'), 'to' => $this->path('groupfolder', 'team', 'clean')];
		[$plan, $state] = $this->plan($alice, 'files_move', $move);
		$this->assertTrue($plan['crossStorage'] ?? false);
		$done = $alice->write('files_move', $move + ['plan_state' => $state]);
		$this->assertTrue($done->ok(), 'moving a clean folder between storages: ' . $done->describe());
		$this->assertSame(['clean', 1], [$done->json()['folderCheck']['state'], $done->json()['folderCheck']['items']]);
		$this->assertFile($this->path('groupfolder', 'team', 'clean', 'inner.txt'), 'inside');
		$this->assertFalse($this->exists(self::ALICE, $move['from']));
	}

	public function testAFolderWithAnExcludedDescendantStaysWithTheGenericRefusal(): void {
		$alice = $this->scene();
		$this->makeFile('home', 'mixed/open.txt', 'open');
		$this->tag($this->makeFile('home', 'mixed/sub/secret-name.txt', 'secret'));
		$move = $this->away('mixed');
		foreach (['plan' => $alice->tool('files_move', $move), 'confirmed' => $alice->write('files_move', $move)] as $step => $reply) {
			$this->assertKept($reply, "folder with an excluded item, $step");
			$this->assertStringNotContainsString('secret-name', $reply->raw);
		}
		$this->makeFolder('home', 'empty');
		$batch = ['moves' => [$this->away('empty'), $move]];
		$this->assertKept($alice->tool('files_move_batch', $batch), 'batch, plan');
		$this->assertKept($alice->write('files_move_batch', $batch), 'batch, confirmed');
		$this->assertSame([], $this->listNames($alice, $this->path('home', 'elsewhere')), 'nothing moved, the empty folder of the batch included');
		$this->assertRefusedAsNotFound($alice->tool('files_move', $this->away('locked')), 'the excluded folder itself');
	}

	public function testATagAppliedBetweenThePlanAndTheConfirmationKeepsTheFolder(): void {
		$alice = $this->scene();
		$inner = $this->makeFile('home', 'clean/inner.txt', 'inside');
		$move = $this->away('clean');
		[, $state] = $this->plan($alice, 'files_move', $move);
		$this->tag($inner);
		$this->assertKept($alice->write('files_move', $move + ['plan_state' => $state]), 'the confirmation after the tag');
		$this->assertFile($this->path('home', 'clean', 'inner.txt'), 'inside');
	}

	public function testAConfirmationWithoutTheStateOfThePlanMovesNothing(): void {
		$alice = $this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$reply = $alice->write('files_move', $move);
		$this->assertTrue($this->exists(self::ALICE, $move['from']), $reply->describe());
		$this->assertFalse($this->exists(self::ALICE, $move['to']));
		$this->assertIsString($reply->structured()['plan_state'] ?? null, 'the answer is the plan: ' . $reply->describe());
	}

	public function testABatchMovesCheckedFoldersAndUndoBringsThemBack(): void {
		$alice = $this->scene();
		$this->makeFolder('home', 'empty');
		$this->makeFile('home', 'clean/inner.txt', 'inside');
		$batch = ['moves' => [$this->away('empty'), $this->away('clean')]];
		[, $state] = $this->plan($alice, 'files_move_batch', $batch);
		$done = $alice->write('files_move_batch', $batch + ['plan_state' => $state]);
		$this->assertTrue($done->ok(), 'batch: ' . $done->describe());
		$this->assertCount(2, $done->json()['folderChecks']);
		$this->assertFile($this->path('home', 'elsewhere', 'clean', 'inner.txt'), 'inside');

		$undo = ['batch_id' => $done->json()['batch_id']];
		[, $state] = $this->plan($alice, 'files_undo_batch', $undo);
		$back = $alice->write('files_undo_batch', $undo + ['plan_state' => $state]);
		$this->assertTrue($back->ok(), 'undo: ' . $back->describe());
		$this->assertCount(2, $back->json()['folderChecks']);
		$this->assertFile($this->path('home', 'clean', 'inner.txt'), 'inside');
		$this->assertTrue($this->exists(self::ALICE, $this->path('home', 'empty')));
	}

	/** An entry the user may not read is left out of every listing there, so nothing proves such a folder. */
	public function testATeamFolderWithAdvancedPermissionsIsNotProved(): void {
		$alice = $this->scene('groupfolder');
		$this->makeFolder('groupfolder', 'empty');
		$manager = Server::get('OCA\\GroupFolders\\Folder\\FolderManager');
		$id = $this->node(self::ALICE, '/' . $this->groupfolder())->getMountPoint()->getFolderId();
		$manager->setFolderACL($id, true);
		try {
			$this->assertKept($alice->tool('files_move', $this->away('empty', 'groupfolder')), 'Team folder with advanced permissions');
		} finally {
			$manager->setFolderACL($id, false);
		}
		$this->assertTrue($alice->tool('files_move', $this->away('empty', 'groupfolder'))->ok(), 'the same folder without them');
	}

	// --- the same move in this process ------------------------------------------------------------------------------

	/** @param callable(): mixed $work what runs as alice, with the policy of an MCP call */
	private function asAlice(callable $work): mixed {
		return NativeActorContext::run(self::ALICE, static fn () => Server::get(GrantPolicy::class)->within(self::ALICE, \Closure::fromCallable($work)));
	}

	/** @param array{from:string, to:string} $move planned and confirmed as files_move does @return array<string, mixed> receipt */
	private function moveHere(array $move): array {
		$files = Server::get(Reorganization::class);
		$root = $this->userFolder(self::ALICE);
		$plan = $files->planMove($root, self::ALICE, $move['from'], $move['to'], null);
		return $files->move($root, self::ALICE, $move['from'], $move['to'], null, false, $plan['plan_state']);
	}

	/** @param string $event core event @param callable(object): void $act listener @param callable(): void $work what runs while it listens */
	private function listening(string $event, callable $act, callable $work): void {
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener($event, $act);
		try {
			$work();
		} finally {
			$dispatcher->removeListener($event, $act);
		}
	}

	/** @param string $path user-relative path @return void the mount there answers with its own storage, without the check */
	private function assertNoWrapperLeft(string $path): void {
		$storage = Server::get(IMountManager::class)->find('/' . self::ALICE . '/files' . $path)?->getStorage();
		$this->assertNotNull($storage);
		$this->assertFalse($storage->instanceOfStorage(ExclusiveMoveWrapper::class));
	}

	public function testATagAppliedDuringTheMoveGivesAnUncertainReceiptAndUndoesNothing(): void {
		$this->scene();
		$this->makeFile('home', 'clean/inner.txt', 'inside');
		$move = $this->away('clean');
		$this->asAlice(function () use ($move): void {
			$seen = 0;
			$tag = function (NodeRenamedEvent $event) use ($move, &$seen): void {
				if (str_ends_with($event->getTarget()->getPath(), $move['to'])) {
					$seen++;
					$this->tag($this->node(self::ALICE, $move['to'] . '/inner.txt'));
				}
			};
			$this->listening(NodeRenamedEvent::class, $tag, function () use ($move): void {
				try {
					$this->moveHere($move);
					$this->fail('The tag of the move must not go unnoticed');
				} catch (UncertainWriteFailure $failure) {
					$this->assertSame(FolderMoveMessages::unconfirmed(), $failure->getMessage());
				}
			});
			$this->assertSame(1, $seen, 'core announced the move once');
			$this->assertNoWrapperLeft($move['to']);
		});
		$this->assertFile($move['to'] . '/inner.txt', 'inside');
		$this->assertFalse($this->exists(self::ALICE, $move['from']));
	}

	public function testAnExcludedItemThatArrivesBeforeTheLockStopsTheNativeMove(): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$this->asAlice(function () use ($move): void {
			$create = function (BeforeNodeRenamedEvent $event) use ($move): void {
				$source = $event->getSource();
				if ($source instanceof Folder && str_ends_with($source->getPath(), $move['from'])) {
					$this->tag($source->newFile('late.txt', 'late'));
				}
			};
			$this->listening(BeforeNodeRenamedEvent::class, $create, function () use ($move): void {
				try {
					$this->moveHere($move);
					$this->fail('The late item must stop the move');
				} catch (ToolFailure $failure) {
					$this->assertSame(FolderMoveMessages::refused(), $failure->getMessage());
				}
			});
			$this->assertNoWrapperLeft($move['from']);
		});
		$this->assertFile($move['from'] . '/late.txt', 'late');
		$this->assertFalse($this->exists(self::ALICE, $move['to']));
	}

	/** Runs a move that must be refused while the listener acts before the lock. @param array{from:string, to:string} $move move @param callable(BeforeNodeRenamedEvent): void $act what happens in the `rename` signal of the source @param string $message expected refusal @param bool $restored whether the mount must answer with its own storage again */
	private function assertStoppedBy(array $move, callable $act, string $message, bool $restored = true): void {
		$this->asAlice(function () use ($move, $act, $message, $restored): void {
			$seen = 0;
			$listener = static function (BeforeNodeRenamedEvent $event) use ($move, $act, &$seen): void {
				if ($seen === 0 && str_ends_with($event->getSource()->getPath(), $move['from'])) {
					$seen++;
					$act($event);
				}
			};
			$this->listening(BeforeNodeRenamedEvent::class, $listener, function () use ($move, $message): void {
				try {
					$this->moveHere($move);
					$this->fail('The move must be refused');
				} catch (ToolFailure $failure) {
					$this->assertSame($message, $failure->getMessage());
				}
			});
			$this->assertSame(1, $seen, 'the listener acted before the lock');
			if ($restored) {
				$this->assertNoWrapperLeft($move['from']);
			}
		});
		$this->assertFalse($this->exists(self::ALICE, $move['to']));
	}

	/** Nextcloud lists the children of the id a node was read with, so the node of the plan would still look empty. */
	public function testAnotherFolderAtTheSamePathBeforeTheLockIsNotMoved(): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$this->assertStoppedBy($move, function () use ($move): void {
			// Below the View, as a process that does not wait for its locks: only the cache and the disk change.
			$mount = Server::get(IMountManager::class)->find('/' . self::ALICE . '/files' . $move['from']);
			$storage = $mount->getStorage();
			$path = $mount->getInternalPath('/' . self::ALICE . '/files' . $move['from']);
			$this->assertTrue($storage->rename($path, $path . '-aside'));
			$storage->getCache()->move($path, $path . '-aside');
			$this->assertTrue($storage->mkdir($path));
			$storage->file_put_contents($path . '/secret.txt', 'secret');
			$storage->getScanner()->scan($path);
			$this->tag($this->node(self::ALICE, $move['from'] . '/secret.txt'));
		}, FolderMoveMessages::refused());
		$this->assertFile($move['from'] . '/secret.txt', 'secret');
		$this->assertTrue($this->exists(self::ALICE, $move['from'] . '-aside'));
	}

	public function testACleanFileThatArrivesBeforeTheLockNeedsANewPlan(): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$this->assertStoppedBy($move, static function (BeforeNodeRenamedEvent $event): void {
			$source = $event->getSource();
			if ($source instanceof Folder) {
				$source->newFile('late.txt', 'late');
			}
		}, FolderMoveMessages::changed());
		$this->assertFile($move['from'] . '/late.txt', 'late');
	}

	/** @return array<string, array{string, string, bool}> the last hook of Node::move before the View and the signal of the View, over the destination alone and over both ends */
	public static function remaps(): array {
		$events = ['before the View' => '\OCP\Files::preRename', 'in the signal of the View' => BeforeNodeRenamedEvent::class];
		$cases = [];
		foreach ($events as $when => $event) {
			foreach (['destination' => 'elsewhere', 'both ends' => ''] as $where => $below) {
				$cases["$where, $when"] = [$event, $below, false];
				$cases["$where, $when, with preWrite stopped"] = [$event, $below, true];
			}
		}
		return $cases;
	}

	/**
	 * A listener puts another storage behind the path of the destination, or of both ends, after the check locked the
	 * first one. Its lock keys are other ones, so no lock of this operation protects it: the move must stop before it.
	 */
	#[DataProvider('remaps')]
	public function testAMountWithOtherLockKeysDuringTheMoveStopsItBeforeAnyEffect(string $event, string $below, bool $stopped): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$other = new \OC\Files\Storage\Temporary([]);
		if ($below === '') {
			$other->mkdir('empty');
			$other->file_put_contents('empty/secret.txt', 'secret');
			$other->mkdir('elsewhere');
		}
		$other->getScanner()->scan('');
		$point = '/' . self::ALICE . '/files' . dirname($move['from']) . ($below === '' ? '' : "/$below") . '/';
		$mounts = Server::get(IMountManager::class);
		$this->asAlice(function () use ($move, $event, $stopped, $other, $point, $mounts): void {
			$seen = 0;
			$remap = static function () use ($other, $point, $mounts, &$seen): void {
				if ($seen++ === 0) {
					$mounts->addMount(new \OC\Files\Mount\MountPoint($other, $point));
				}
			};
			$refused = function () use ($move): void {
				try {
					$this->moveHere($move);
					$this->fail('The move must be refused');
				} catch (ToolFailure $failure) {
					$this->assertSame(FolderMoveMessages::refused(), $failure->getMessage());
				}
			};
			try {
				$this->listening($event, $remap, fn () => $stopped ? $this->withoutPreWrite($refused) : $refused());
			} finally {
				$mounts->removeMount($point);
				// The View releases its shared locks through the mounts it finds last, so the first ones stay until the request ends.
				Server::get(\OCP\Lock\ILockingProvider::class)->releaseAll();
			}
			$this->assertGreaterThan(0, $seen, 'the listener acted during the move');
			$this->assertNoWrapperLeft($move['from']);
		});
		$this->assertSame($below === '', $other->file_exists('empty/secret.txt'), 'the other storage keeps what it had');
		$this->assertFalse($other->file_exists($below === '' ? 'elsewhere/empty' : 'empty'), 'and received nothing');
		$this->assertTrue($this->exists(self::ALICE, $move['from']));
		$this->assertFalse($this->exists(self::ALICE, $move['to']));
	}

	/** Another app may stop `preWrite` for good, and Node::move still calls the View. @param callable(): void $work what runs meanwhile */
	private function withoutPreWrite(callable $work): void {
		$this->listening('\OCP\Files::preWrite', static fn (Event $event) => $event->stopPropagation(), $work);
	}

	public function testAMoveWhosePreWriteEventIsStoppedIsRefused(): void {
		$this->scene();
		$this->makeFile('home', 'clean/inner.txt', 'inside');
		$move = $this->away('clean');
		$this->withoutPreWrite(fn () => $this->assertStoppedBy($move, static function (): void {
		}, FolderMoveMessages::refused()));
		$this->assertFile($move['from'] . '/inner.txt', 'inside');
	}

	/** Listing a folder with a mount in a missing subfolder creates that subfolder, so the plan must refuse without listing. */
	public function testThePlanOfAFolderWithAMountInsideCreatesNothing(): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$other = new \OC\Files\Storage\Temporary([]);
		$other->getScanner()->scan('');
		$point = '/' . self::ALICE . '/files' . $move['from'] . '/missing/inner/';
		$mounts = Server::get(IMountManager::class);
		$this->asAlice(function () use ($move, $other, $point, $mounts): void {
			$mounts->addMount(new \OC\Files\Mount\MountPoint($other, $point));
			try {
				$this->moveHere($move);
				$this->fail('The plan must be refused');
			} catch (ToolFailure $failure) {
				$this->assertSame(FolderMoveMessages::refused(), $failure->getMessage());
			} finally {
				$mounts->removeMount($point);
			}
		});
		$this->assertFalse($this->exists(self::ALICE, $move['from'] . '/missing'));
	}

	/** Another wrapper on the mount of the target would stand between Nextcloud and the check. */
	public function testAMountWrappedDuringTheMoveIsRefused(): void {
		$this->scene();
		$this->makeFile('home', 'clean/inner.txt', 'inside');
		$move = $this->away('clean');
		$mount = $native = null;
		try {
			$this->assertStoppedBy($move, static function () use ($move, &$mount, &$native): void {
				$mount = Server::get(IMountManager::class)->find('/' . self::ALICE . '/files' . $move['to']);
				$native = $mount->getStorage()->getWrapperStorage();
				$mount->wrapStorage(static fn (string $path, object $storage): Wrapper => new Wrapper(['storage' => $storage]));
			}, FolderMoveMessages::refused(), false);
		} finally {
			$mount?->wrapStorage(static fn (): object => $native);
		}
		$this->assertFile($move['from'] . '/inner.txt', 'inside');
		$login = $this->login(self::ALICE);
		$status = Http::request('PUT', Http::BASE . '/remote.php/dav/files/' . rawurlencode(self::ALICE) . $move['to'],
			['Authorization: ' . $login->authorization(), 'Content-Type: application/octet-stream'], 'free')['status'];
		$this->assertContains($status, [201, 204], 'the target is not left locked');
	}

	/** The premise of the whole check: while it runs, another process cannot create anything in the folder. */
	public function testAnotherProcessCannotCreateInTheFolderWhileTheCheckRuns(): void {
		$this->scene();
		$this->makeFolder('home', 'empty');
		$move = $this->away('empty');
		$login = $this->login(self::ALICE);
		$put = static fn (string $path): int => Http::request('PUT', Http::BASE . '/remote.php/dav/files/' . rawurlencode(self::ALICE) . $path,
			['Authorization: ' . $login->authorization(), 'Content-Type: application/octet-stream'], 'peer')['status'];
		$during = null;
		$this->asAlice(function () use ($move, $put, &$during): void {
			$source = $this->node(self::ALICE, $move['from']);
			$target = $this->userFolder(self::ALICE)->getFullPath($move['to']);
			$moved = Server::get(ExclusiveFolderMove::class)->run($source, $target, static function () use ($move, $put, &$during): void {
				$during = $put($move['from'] . '/peer.txt');
			}, static fn (): Node => $source->move($target));
			$this->assertSame([], $moved->getDirectoryListing());
		});
		$this->assertSame(423, $during, 'the peer is answered Locked');
		$this->assertContains($put($move['to'] . '/peer.txt'), [201, 204], 'and writes again after the move');
	}
}
