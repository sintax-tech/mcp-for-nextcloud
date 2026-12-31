<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Collectives;

use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicy, PlanChanged};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Collectives\Attaching\AttachmentBudget;
use OCA\Mcp\Modules\Collectives\Integration\AttachmentTargetChanged;
use OCA\Mcp\Modules\Collectives\Tools\AttachFiles;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCP\Files\{File, Folder};
use OCP\IConfig;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

/** Attaching a list of files to one page: one plan, one confirmation and a receipt that accounts for every file. */
final class AttachFilesTest extends TestCase {
	private const TOOL = 'collectives_attach_files';

	private CollectivesRig $rig;
	private AttachmentRig $ports;
	private string $directory;

	/** @return void a page "Guide" without attachments and the ports of the copies */
	protected function setUp(): void {
		$this->rig = new CollectivesRig($this);
		$this->ports = new AttachmentRig($this, $this->rig);
		$this->directory = CollectivesScene::ROOT . '/.attachments.' . CollectivesScene::$ids['Guide.md'];
	}

	/** @return void the tool stays under the existing edit grant, needs the Collectives capability and can never skip its confirmation */
	public function testTheToolUsesTheEditGrantAndAlwaysConfirms(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$definition = AttachFiles::definition();
		$this->assertSame([$definition->name => $definition->operation], LegacyCatalogContract::COLLECTIVES_TOOLS_1_8_0);
		$this->assertStringNotContainsString(self::TOOL, (string)json_encode(ConfirmationPolicy::OPERATIONS));
	}

	/** @return void nineteen photos take one plan and one confirmation, create the folder once and come back in order */
	public function testNineteenFilesTakeOnePlanAndOneConfirmation(): void {
		$arguments = $this->arguments($this->ports->photos(19));
		$before = CollectivesScene::$tree->nodes;
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->assertSame($before, CollectivesScene::$tree->nodes, 'the plan writes nothing');
		$this->assertSame([19, 18, true], [$plan['count'], $plan['items'][18]['index'], $plan['creates_attachment_folder']]);
		$text = (string)$this->rig->module()->renderPlan(self::TOOL, $plan);
		$this->assertStringContainsString('Attach 19 files to page **Guide** (', $text);
		$this->assertStringContainsString("\n- 19: **photo-19.png** from /Photos/photo-19.png (8 bytes)", $text);
		$this->assertSame(19 + 1 + count($plan['notices']), substr_count($text, "\n- "), 'every file, the new folder and the notices');

		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 19, 'applied' => 19, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame(['created', 'Guide', '19 of 19 done and verified.'], [$receipt['attachment_folder'], $receipt['title'], $receipt['message']]);
		$this->assertSame(array_map(static fn (int $i): string => 'photo-' . $i . '.png', range(1, 19)), $this->ports->written);
		$this->assertSame($receipt['markdown'], implode("\n\n", array_column($receipt['applied'], 'markdown')));
		$this->assertStringStartsWith('![', $receipt['markdown']);
		$this->assertSame('image 7', CollectivesScene::$tree->nodes[$this->directory . '/photo-7.png']['content']);
		$this->assertSame($before[CollectivesScene::ROOT . '/Guide.md'], CollectivesScene::$tree->nodes[CollectivesScene::ROOT . '/Guide.md'],
			'the page text is a separate edit');
	}

	/** @return void a list with an item that cannot be attached is refused as a whole, naming the item */
	public function testOneBadItemRefusesTheListBeforeAnyWrite(): void {
		$files = $this->ports->photos(3);
		CollectivesScene::$tree->addFile($this->directory . '/taken.png', 'old', 'image/png');
		$cases = [
			'Item 3 (files[2]): Resource not found in Nextcloud. Nothing was changed.' => [2 => ['source_path' => '/Photos/missing.png']],
			'Item 2 (files[1]): It repeats item 1 of the list. Nothing was changed.' => [1 => ['source_path' => '/Photos/photo-1.png', 'name' => 'b.png']],
			'Item 3 (files[2]): Item 1 of the list uses the same attachment name. Choose another name. Nothing was changed.'
				=> [2 => ['source_path' => '/Photos/photo-3.png', 'name' => 'photo-1.png']],
			'Item 1 (files[0]): A page attachment already has this name. Choose another attachment name. Nothing was changed.'
				=> [0 => ['source_path' => '/Photos/photo-1.png', 'name' => 'taken.png']],
		];
		$before = CollectivesScene::$tree->nodes;
		foreach ($cases as $message => $change) {
			$this->assertSame($message, $this->refusal(array_replace($files, $change)));
		}
		try {
			$this->rig->module()->preview(self::TOOL, $this->arguments(array_replace($files, [1 => ['source_path' => '/Photos/photo-2.png', 'name' => 'a/b.png']])), 'alice');
			$this->fail('An invalid name was accepted');
		} catch (ArgumentValidationException $refusal) {
			$this->assertSame('files[1].name', $refusal->details()['field']);
		}
		CollectivesScene::$tree->freeSpace = 10;
		$this->assertSame(CommonMessages::insufficientQuota(), $this->refusal($files), 'the whole list has to fit, not only each file');
		$this->assertSame($before, CollectivesScene::$tree->nodes);
	}

	/** @return void a page the actor cannot edit answers like a missing one, without naming any item */
	public function testAPageWithoutAccessStaysOpaque(): void {
		$files = $this->ports->photos(1);
		$this->ports->hidden = CollectivesScene::$ids['Guide.md'];
		$hidden = $this->refusal($files);
		$this->ports->hidden = null;
		$this->assertSame(CommonMessages::notFound(), $hidden);
		$this->assertSame($hidden, $this->refusal($files, ['page_id' => 99999]));
	}

	/** @return void a name taken and a source gone during the call fail alone; the other files are still attached */
	public function testAnItemThatFailsLetsTheOthersGoOn(): void {
		$arguments = $this->arguments($this->ports->photos(4));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = function (string $path): void {
			if ($path === '/Photos/photo-1.png') {
				$this->ports->unreadable = ['/Photos/photo-3.png'];
			}
			if ($path === '/Photos/photo-2.png') {
				CollectivesScene::$tree->addFile($this->directory . '/photo-2.png', 'somebody else', 'image/png');
			}
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 4, 'applied' => 2, 'failed' => 2, 'uncertain' => 0, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([0, 3], array_column($receipt['applied'], 'index'));
		$this->assertSame([1, 2], array_column($receipt['failed'], 'index'));
		$this->assertSame('A page attachment already has this name. Choose another attachment name.', $receipt['failed'][0]['reason']);
		$this->assertSame('somebody else', CollectivesScene::$tree->nodes[$this->directory . '/photo-2.png']['content']);
		$this->assertStringNotContainsString('photo-2', $receipt['markdown']);
		$this->assertStringContainsString('Do not repeat the whole list.', $receipt['message']);
	}

	/** @return array<string, array{\Throwable|array<string, mixed>, string}> how the second copy ends, and the group it belongs to */
	public static function endings(): array {
		return [
			'unverified copy' => [['verified' => false, 'message' => 'Check the partial attachment.'], 'uncertain'],
			'hidden after the write' => [new ToolFailure(CommonMessages::notFound()), 'uncertain'],
			'refused after the write' => [new UncertainWriteFailure('secret-path is gone'), 'uncertain'],
			'unexpected failure' => [new \RuntimeException('storage detail'), 'uncertain'],
			'full quota' => [new ToolFailure(CommonMessages::insufficientQuota()), 'failed'],
			'locked page' => [new LockedException('files/secret-path'), 'failed'],
		];
	}

	/**
	 * @dataProvider endings
	 * @param \Throwable|array<string, mixed> $ending what the protected creation does @param string $group where the item belongs
	 * @return void the call ends there, keeps what was verified and never shows an internal message
	 */
	public function testAnUnconfirmedOrRefusedWriteEndsTheCall(\Throwable|array $ending, string $group): void {
		$arguments = $this->arguments($this->ports->photos(4));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->outcomes = ['photo-2.png' => $ending];
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([0], array_column($receipt['applied'], 'index'));
		$this->assertSame([1], array_column($receipt[$group], 'index'));
		$this->assertSame([2, 3], array_column($receipt['not_attempted'], 'index'));
		$this->assertNotSame('', $receipt['stopped']);
		$this->assertSame(['photo-1.png', 'photo-2.png'], $this->ports->written);
		$this->assertDoesNotMatchRegularExpression('/storage detail|secret-path/', (string)json_encode($receipt));
	}

	/** @return void a page edited or hidden while the call runs ends it, with the finished copies in the receipt */
	public function testAPageThatChangesEndsTheCall(): void {
		$changes = [
			static function (): void {
				CollectivesScene::$tree->nodes[CollectivesScene::ROOT . '/Guide.md']['etag'] = 'edited';
			},
			function (): void {
				$this->ports->hidden = CollectivesScene::$ids['Guide.md'];
			},
			static function (): void {
				CollectivesScene::$collectives[7]['canEdit'] = false;
			},
		];
		foreach ($changes as $case => $change) {
			$this->setUp();
			$arguments = $this->arguments($this->ports->photos(3));
			$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
			$this->ports->afterRead = static fn (string $path) => $path === '/Photos/photo-2.png' ? $change() : null;
			$receipt = $this->confirm($arguments, $plan);
			$this->assertSame(['total' => 3, 'applied' => 1, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 2], $receipt['batch']);
			$this->assertSame('The page or its attachment folder changed, or is no longer available.', $receipt['stopped']);
			$this->assertSame(['photo-1.png'], $this->ports->written);
			if ($case !== 1) {
				$this->assertSame(['Guide', 'photo-1.png'], [$receipt['title'], $receipt['applied'][0]['label']]);
				$this->assertSame($receipt['stopped'], $receipt['not_attempted'][1]['reason']);
				continue;
			}
			$this->assertSame(['batch', 'message', 'stopped', 'attachment_folder', 'applied', 'failed', 'uncertain', 'not_attempted'], array_keys($receipt));
			$this->assertSame([[['index' => 0]], [['index' => 1], ['index' => 2]]], [$receipt['applied'], $receipt['not_attempted']],
				'a page hidden meanwhile leaves only counts, positions and the folder this call made');
			$this->assertSame(WriteOutcome::Incomplete, (new WriteOutcomeReader())->result(ToolResult::json($receipt)));
		}
	}

	/** @return void a copy hidden before the call ends keeps its position in the receipt and loses its name and Markdown */
	public function testACopyHiddenMeanwhileIsNotNamed(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = function (string $path): void {
			if ($path === '/Photos/photo-2.png') {
				$this->ports->hidden = CollectivesScene::$tree->nodes[$this->directory . '/photo-1.png']['id'];
			}
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([2, ['index' => 0]], [$receipt['batch']['applied'], $receipt['applied'][0]]);
		$this->assertSame([$receipt['applied'][1]['markdown'], 'Guide'], [$receipt['markdown'], $receipt['title']]);
		$this->assertStringNotContainsString('photo-1', (string)json_encode($receipt));
	}

	/** @return void a folder somebody else makes at the last moment is never taken for the one of this call: the actor is asked again */
	public function testAFolderMadeBySomebodyElseIsNeverAdopted(): void {
		$tree = CollectivesScene::$tree;
		$peer = null;
		$tree->beforeDestination = function (string $path) use ($tree, &$peer): void {
			if ($path === $this->directory) {
				$peer ??= $tree->addFolder($path);
			}
		};
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->assertTrue($plan['creates_attachment_folder']);
		$this->assertFalse($this->planChanged($arguments, $plan)['creates_attachment_folder']);
		$this->assertNotNull($peer);
		$this->assertSame([$peer, []], [$tree->nodes[$this->directory]['id'], $this->ports->written]);

		unset($tree->nodes[$this->directory]);
		$peer = null;
		$single = ['collective_id' => 7, 'page_id' => CollectivesScene::$ids['Guide.md'], 'source_path' => '/Photos/photo-1.png'];
		$plan = $this->rig->module()->preview('collectives_attach_file', $single, 'alice');
		try {
			$this->rig->module()->call('collectives_attach_file', $single + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
			$this->fail('A folder made by somebody else was adopted');
		} catch (ToolFailure $refusal) {
			$this->assertSame(CommonMessages::notFound(), $refusal->getMessage());
		}
		$this->assertSame([], $this->ports->written);
	}

	/** @return void a source refused between its read and the write, as when its download is revoked, is not attached nor worth a folder */
	public function testASourceRefusedAfterItsReadIsNotAttached(): void {
		$revoke = function (string $path): void {
			if ($path === '/Photos/photo-1.png') {
				$this->ports->unreadable = [$path];
			}
		};
		$arguments = $this->arguments($this->ports->photos(1));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = $revoke;
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([1, 'missing', []], [$receipt['batch']['failed'], $receipt['attachment_folder'], $this->ports->written]);
		$this->assertArrayNotHasKey($this->directory, CollectivesScene::$tree->nodes);

		$this->setUp();
		$arguments = $this->arguments($this->ports->photos(3));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = $revoke;
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([[0], [1, 2]], [array_column($receipt['failed'], 'index'), array_column($receipt['applied'], 'index')]);
		$this->assertSame(CommonMessages::notFound(), $receipt['failed'][0]['reason']);
		$this->assertSame(['photo-2.png', 'photo-3.png'], $this->ports->written);
	}

	/** @return void a source revoked once the page is locked and its destination was read again gets neither a folder nor a copy */
	public function testASourceRevokedUnderThePageLockIsNotWritten(): void {
		// Looks at the destination for the first file: before and under the lock of the folder, then of the copy.
		foreach ([2 => 'missing', 4 => 'created'] as $look => $folder) {
			$this->setUp();
			$arguments = $this->arguments($this->ports->photos(2));
			$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
			$written = null;
			$this->ports->onLook = function (int $at) use ($look, &$written): void {
				if ($at === $look && $this->ports->written === []) {
					$this->ports->unreadable = ['/Photos/photo-1.png'];
					$written = isset(CollectivesScene::$tree->nodes[$this->directory]) ? 'created' : 'missing';
				}
			};
			$receipt = $this->confirm($arguments, $plan);
			$this->assertSame($folder, $written, 'the folder when the source was revoked');
			$this->assertSame([[0], [1]], [array_column($receipt['failed'], 'index'), array_column($receipt['applied'], 'index')]);
			$this->assertSame(['photo-2.png'], $this->ports->written);
		}
	}

	/** @return void the single attachment looks at its source under the page lock too, before the folder and before the copy */
	public function testASingleSourceRevokedUnderThePageLockIsNotWritten(): void {
		foreach ([false, true] as $folder) {
			$this->setUp();
			$this->ports->photos(1);
			$folder && CollectivesScene::$tree->addFolder($this->directory);
			$arguments = ['collective_id' => 7, 'page_id' => CollectivesScene::$ids['Guide.md'], 'source_path' => '/Photos/photo-1.png'];
			$plan = $this->rig->module()->preview('collectives_attach_file', $arguments, 'alice');
			// The first look after the read is the plan built again, the second one is under the lock.
			$this->ports->onLook = function (int $at): void {
				if ($at === 2) {
					$this->ports->unreadable = ['/Photos/photo-1.png'];
				}
			};
			try {
				$this->rig->module()->call('collectives_attach_file', $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
				$this->fail('A revoked source was attached');
			} catch (ToolFailure $refusal) {
				$this->assertSame(CommonMessages::notFound(), $refusal->getMessage());
			}
			$this->assertSame(['/Photos/photo-1.png'], $this->ports->unreadable);
			$this->assertSame([[], $folder], [$this->ports->written, isset(CollectivesScene::$tree->nodes[$this->directory])]);
		}
	}

	/** @return void a source that cannot be checked under the lock ends the call; its item was never written, so it is not uncertain */
	public function testAFailedLastLookIsNotAnUncertainCopy(): void {
		$arguments = $this->arguments($this->ports->photos(3));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->onLook = function (int $at): void {
			if ($at === 2 && $this->ports->written === ['photo-1.png']) {
				$this->ports->sourceFailure = new \RuntimeException('storage detail');
			}
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 3, 'applied' => 1, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 2], $receipt['batch']);
		$this->assertSame(['photo-1.png'], $this->ports->written);
		$this->assertStringNotContainsString('storage detail', (string)json_encode($receipt));
	}

	/** @return void a copy whose name another file took before the call ended is uncertain, with neither name nor Markdown */
	public function testAReplacedCopyIsUncertain(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = function (string $path): void {
			if ($path === '/Photos/photo-2.png') {
				unset(CollectivesScene::$tree->nodes[$this->directory . '/photo-1.png']);
				CollectivesScene::$tree->addFile($this->directory . '/photo-1.png', 'image 1', 'image/png');
			}
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 2, 'applied' => 1, 'failed' => 0, 'uncertain' => 1, 'not_attempted' => 0], $receipt['batch']);
		$this->assertSame([['index' => 0, 'reason' => 'The attachment may be incomplete. Check the page attachments before trying again.']], $receipt['uncertain']);
		$this->assertSame($receipt['applied'][0]['markdown'], $receipt['markdown']);
		$this->assertStringNotContainsString('photo-1', (string)json_encode($receipt));
		$this->assertStringStartsWith('1 of 2', $receipt['message']);
	}

	/** @return void another folder under the same name ends the call even when it already has a file of that name */
	public function testAnotherFolderIsNotTakenForACollision(): void {
		foreach ([1, 2] as $look) {
			$this->setUp();
			$arguments = $this->arguments($this->ports->photos(3));
			$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
			$swapped = false;
			$this->ports->onLook = function (int $at) use ($look, &$swapped): void {
				if ($at === $look && !$swapped && $this->ports->written === ['photo-1.png']) {
					$swapped = true;
					$tree = CollectivesScene::$tree;
					unset($tree->nodes[$this->directory], $tree->nodes[$this->directory . '/photo-1.png']);
					$tree->addFolder($this->directory);
					$tree->addFile($this->directory . '/photo-2.png', 'somebody else', 'image/png');
				}
			};
			$receipt = $this->confirm($arguments, $plan);
			$this->assertTrue($swapped);
			$this->assertSame([0, 0, 2], [$receipt['batch']['failed'], $receipt['batch']['uncertain'], $receipt['batch']['not_attempted']]);
			$this->assertSame('The page or its attachment folder changed, or is no longer available.', $receipt['stopped']);
			$this->assertSame(['photo-1.png'], $this->ports->written);
		}
	}

	/** @return void a page saved after it was loaded is noticed under its lock, although the loaded node still has the old ETag */
	public function testAStalePageIsNoticedUnderTheLock(): void {
		$tree = CollectivesScene::$tree;
		$guide = CollectivesScene::ROOT . '/Guide.md';
		$etag = $tree->nodes[$guide]['etag'];
		$page = $this->createMock(File::class);
		$page->method('getId')->willReturn(CollectivesScene::$ids['Guide.md']);
		$page->method('getName')->willReturn('Guide.md');
		$page->method('getEtag')->willReturn($etag);
		$page->method('isUpdateable')->willReturn(true);
		$page->method('getParent')->willReturnCallback(static fn (): Folder => $tree->node(CollectivesScene::ROOT));
		$page->method('lock')->willReturnCallback(static function () use ($tree, $guide): void {
			$tree->nodes[$guide]['etag'] = 'saved';
		});
		$target = $this->ports->attachments->inspect('alice', $page, 'a.png');
		foreach ([fn (): array => $this->ports->attachments->create('alice', $page, $target, 'bytes', $etag, static fn () => null),
			fn (): int => $this->ports->attachments->createFolder('alice', $page, $target, $etag, static fn () => null)] as $write) {
			try {
				$write();
				$this->fail('A stale page was accepted');
			} catch (AttachmentTargetChanged) {
				$this->assertSame([], $this->ports->written);
			}
		}
		$this->assertArrayNotHasKey($this->directory, $tree->nodes);
	}

	/** @return void a source or a page that changed after the plan gives a new plan and writes nothing */
	public function testAChangeAfterThePlanAsksAgain(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		CollectivesScene::$tree->nodes['/alice/files/Photos/photo-2.png']['etag'] = 'changed';
		$second = $this->planChanged($arguments, $plan);
		$this->ports->afterRead = static function (): void {
			CollectivesScene::$tree->nodes[CollectivesScene::ROOT . '/Guide.md']['etag'] = 'edited';
		};
		$this->planChanged($arguments, $second);
		$this->assertSame([], $this->ports->written);
		$this->assertArrayNotHasKey($this->directory, CollectivesScene::$tree->nodes);
	}

	/** @return void a folder Nextcloud was asked for and that cannot be confirmed is reported, never retried */
	public function testAnUnconfirmedFolderIsReported(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = function (): void {
			// The folder appears hidden: an administrator tag rule applies to whatever is created now.
			$this->ports->hidden = $this->nextId();
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['uncertain', 2, []], [$receipt['attachment_folder'], $receipt['batch']['not_attempted'], $this->ports->written]);
		$this->assertStringContainsString('attachment folder could not be confirmed', $receipt['stopped']);
	}

	/** @return void a folder whose lock somebody else holds was not made: a refusal to try again, not a folder to go and check */
	public function testALockedFolderIsARefusalWithNothingWritten(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		CollectivesScene::$tree->beforeDestination = function (string $path): void {
			if ($path === $this->directory) {
				throw new LockedException($path);
			}
		};
		try {
			$this->confirm($arguments, $plan);
			$this->fail('A locked folder gave a receipt');
		} catch (ToolFailure $refusal) {
			$this->assertSame(CommonMessages::locked(), $refusal->getMessage());
			$this->assertSame([], $this->ports->written);
			$this->assertArrayNotHasKey($this->directory, CollectivesScene::$tree->nodes);
		}
		CollectivesScene::$tree->beforeDestination = null;
		$this->assertSame(2, $this->confirm($arguments, $plan)['batch']['applied'], 'the same approval still works');
	}

	/** @return void the time of the call ends before the proxy's, between two files and never inside one */
	public function testTheCallStopsBeforeItsTimeIsOver(): void {
		$now = 0.0;
		$this->rig->bind(BatchClock::class, new BatchClock(static function () use (&$now): float {
			return $now;
		}, 0));
		$arguments = $this->arguments($this->ports->photos(5));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = static function () use (&$now): void {
			$now += 15;
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 5, 'applied' => 3, 'failed' => 0, 'uncertain' => 0, 'not_attempted' => 2], $receipt['batch']);
		$this->assertSame('The time for this call ran out.', $receipt['stopped']);
	}

	/** @return void a check that used up the time leaves none for the first file either: a refusal, with nothing written */
	public function testASlowCheckLeavesNoTimeForTheFirstFile(): void {
		$now = 0.0;
		$this->rig->bind(BatchClock::class, new BatchClock(static function () use (&$now): float {
			return $now += 45;
		}, 0));
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		try {
			$this->confirm($arguments, $plan);
			$this->fail('A file was started without time');
		} catch (ToolFailure $refusal) {
			$this->assertSame('The time for this call ran out. Nothing was changed.', $refusal->getMessage());
		}
		$this->assertSame([], $this->ports->written);
		$this->assertArrayNotHasKey($this->directory, CollectivesScene::$tree->nodes);
	}

	/** @return void the ceiling of one copy is read again before each file: when it no longer fits, the call stops without trying it */
	public function testTheCallStopsWhenTheNextFileNoLongerFits(): void {
		$limit = 1000;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static function () use (&$limit): string {
			return (string)$limit;
		});
		$this->rig->bind(AttachmentBudget::class, new AttachmentBudget($config));
		$arguments = $this->arguments($this->ports->photos(3));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = static function () use (&$limit): void {
			$limit = 2;
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame([1, 2], [$receipt['batch']['applied'], $receipt['batch']['not_attempted']]);
		$this->assertSame('The server has no memory left for the next file.', $receipt['stopped']);
		$this->assertSame('Item 1 (files[0]): The attachment exceeds the limit of 2 bytes. Nothing was changed.', $this->refusal($this->ports->photos(1)));
	}

	/** @return int id the tree gives to the next node */
	private function nextId(): int {
		return max(array_column(CollectivesScene::$tree->nodes, 'id')) + 1;
	}

	/** @param list<array<string, string>> $files list @param array<string, int> $change @return array<string, mixed> arguments for the page "Guide" */
	private function arguments(array $files, array $change = []): array {
		return $change + ['collective_id' => 7, 'page_id' => CollectivesScene::$ids['Guide.md'], 'files' => $files];
	}

	/** @param list<array<string, string>> $files list @param array<string, int> $change @return string why the plan is refused */
	private function refusal(array $files, array $change = []): string {
		try {
			$this->rig->module()->preview(self::TOOL, $this->arguments($files, $change), 'alice');
		} catch (ToolFailure $refusal) {
			return $refusal->getMessage();
		}
		$this->fail('The list was accepted');
	}

	/** @param array<string, mixed> $arguments call @param array<string, mixed> $plan approved plan @return array<string, mixed> receipt */
	private function confirm(array $arguments, array $plan): array {
		$result = $this->rig->module()->call(self::TOOL, $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame($receipt, json_decode((string)json_encode($result['structuredContent']), true));
		return $receipt;
	}

	/** @param array<string, mixed> $arguments call @param array<string, mixed> $plan stale plan @return array<string, mixed> the plan to approve now */
	private function planChanged(array $arguments, array $plan): array {
		try {
			$this->confirm($arguments, $plan);
		} catch (PlanChanged $changed) {
			$this->assertNotSame($plan['plan_state'], $changed->plan['plan_state']);
			return $changed->plan;
		}
		$this->fail('A stale plan was executed');
	}

	/** @return void a page hidden before any copy or folder was made leaves a receipt that says nothing was done */
	public function testAPageHiddenBeforeAnyCopyIsReadAsNothingDone(): void {
		$arguments = $this->arguments($this->ports->photos(2));
		$plan = $this->rig->module()->preview(self::TOOL, $arguments, 'alice');
		$this->ports->afterRead = function (string $path): void {
			if ($path === '/Photos/photo-1.png') {
				$this->ports->unreadable = [$path];
				return;
			}
			$this->ports->hidden = CollectivesScene::$ids['Guide.md'];
		};
		$receipt = $this->confirm($arguments, $plan);
		$this->assertSame(['total' => 2, 'applied' => 0, 'failed' => 1, 'uncertain' => 0, 'not_attempted' => 1], $receipt['batch']);
		$this->assertSame([['index' => 0]], $receipt['failed']);
		$this->assertArrayNotHasKey('attachment_folder', $receipt);
		$this->assertSame(WriteOutcome::Nothing, (new WriteOutcomeReader())->result(ToolResult::json($receipt)));
	}
}
