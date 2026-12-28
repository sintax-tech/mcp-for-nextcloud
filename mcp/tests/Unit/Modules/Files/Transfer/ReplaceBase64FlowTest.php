<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\{PlanRenderer, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Editing\ReplacementReceipt;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Presentation\{EditingMessages, FilesMessages, FilesPlanRenderer, TransferMessages};
use OCA\Mcp\Modules\Files\Transfer\{ReplaceBase64Handler, ReplaceBase64Preview};
use OCA\Mcp\Modules\Files\Writing\{ExpectedFile, PlannedOriginal};
use OCA\Mcp\Platform\FileAccess\{CommonMessages, NodeAccessInfo};
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
use OCP\Files\{File, Folder};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * files_replace_base64 through the protected replacement of Files: a plan without content or effect, a verified write
 * that keeps the id and a copy, and no write with a missing or stale ETag, versions off, invalid content, a hidden file
 * or an unconfirmed shared file.
 */
final class ReplaceBase64FlowTest extends TransferFlowTestCase {
	private const PATH = '/Documentos/Contract.pdf';
	private const NODE = '/alice/files/Documentos/Contract.pdf';

	/** Adds the existing file. */
	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFile(self::NODE, 'old content', 'application/pdf');
	}

	/** @return void the current file, its ETag and copy, and the new size and type */
	public function testPlanHasNoEffectAndNoContent(): void {
		$before = $this->tree->nodes;
		$plan = (new ReplaceBase64Preview($this->receiver, $this->content, $this->limit))
			->plan(['path' => self::PATH, 'content_base64' => base64_encode(self::BYTES)], 'alice');
		self::assertSame($before, $this->tree->nodes);
		self::assertSame(['files_replace_base64', $before[self::NODE]['etag'], $before[self::NODE]['id'], strlen('old content'), strlen(self::BYTES), 'application/pdf'],
			[$plan['action'], $plan['replaces']['etag'], $plan['replaces']['fileId'], $plan['replaces']['size'], $plan['size'], $plan['detectedType']]);
		self::assertSame(array_keys(TransferPlanSamples::replace()), array_keys($plan), 'the readability sample keeps the real keys');
		$text = (string)FilesPlanRenderer::render('files_replace_base64', $plan);
		self::assertStringContainsString('Contract.pdf', $text);
		self::assertStringContainsString(TransferMessages::planReplace(), $text);
		$result = PlanRenderer::result((new ModuleBuilder($this))->build(FilesModule::class), 'files_replace_base64', $plan, false, false);
		self::assertStringContainsString('To confirm, repeat the call with etag `' . $before[self::NODE]['etag'] . '`.', $result['content'][0]['text'],
			'a client that shows the model only the text can still confirm');
		$this->assertNoContent($plan);
		$this->assertNoContent($text);
	}

	/** @return void same id, exact bytes, verified hash and the old content in the copy */
	public function testConfirmedReplacementIsVerified(): void {
		$id = $this->tree->nodes[self::NODE]['id'];
		$receipt = $this->replace();
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
		self::assertSame(['replaced', true, $id, strlen(self::BYTES), hash('sha256', self::BYTES)],
			[$receipt['outcome'], $receipt['verified'], $receipt['fileId'], $receipt['size'], $receipt['sha256']]);
		self::assertCount(1, $this->copies());
		self::assertSame('old content', $this->tree->nodes[$this->copies()[0]]['content']);
	}

	/** @return void a missing ETag, a stale one, invalid content and versions off leave the file and make no copy */
	public function testRefusalsLeaveTheFileUntouched(): void {
		$this->assertRefused(TransferMessages::etagRequired(), fn () => $this->replace(['etag' => null]));
		$this->assertRefused(null, fn () => $this->replace(['etag' => 'stale']));
		$this->assertRefused(TransferMessages::invalidBase64(), fn () => $this->replace(['content_base64' => "YWJj\nZGVm"]));
		$this->enabled = array_values(array_diff($this->enabled, ['files_versions']));
		$this->assertRefused(null, fn () => $this->replace());
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
		self::assertSame([], $this->copies());
	}

	/** @return void a change made after the copy is a conflict that names the copy, and the new bytes of the other client stay */
	public function testChangeAfterTheCopyIsAConflict(): void {
		$this->tree->beforeWrite = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->nodes[self::NODE] = ['content' => 'theirs', 'etag' => 'theirs'] + $this->tree->nodes[self::NODE];
			}
		};
		try {
			$this->replace();
			self::fail('A concurrent change was overwritten');
		} catch (ToolFailure $e) {
			self::assertStringStartsWith(CommonMessages::conflict() . ' ', $e->getMessage());
			self::assertStringContainsString('MCP backups', $e->getMessage());
		}
		self::assertSame('theirs', $this->tree->nodes[self::NODE]['content']);
		self::assertSame('old content', $this->tree->nodes[$this->copies()[0]]['content']);
	}

	/** @return array<string, array{bool}> the copy differs since it was written, or only since the write started */
	public static function copyChanges(): array {
		return ['as soon as it was made' => [false], 'when the write starts' => [true]];
	}

	/**
	 * @param bool $late whether the copy changes only when the write starts
	 * @return void a copy with the size of the original but other bytes is not a copy: nothing is written
	 */
	#[DataProvider('copyChanges')]
	public function testCopyWithOtherBytesStopsTheReplacement(bool $late): void {
		$corrupt = function (string $path) use ($late): void {
			if (($path === self::NODE) === $late) {
				$copy = $this->copies()[0];
				$this->tree->nodes[$copy]['content'] = strrev($this->tree->nodes[$copy]['content']);
			}
		};
		$late ? $this->tree->beforeWrite = $corrupt : $this->tree->afterWrite = $corrupt;
		$this->assertRefused(FilesMessages::backupFailed(), fn () => $this->replace());
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a copy that changes after the write, even with the same size, is reported and never as verified */
	public function testCopyChangedAfterTheWriteIsUncertain(): void {
		$this->tree->afterWrite = function (string $path): void {
			if ($path === self::NODE) {
				$copy = $this->copies()[0];
				$this->tree->nodes[$copy]['content'] = strrev($this->tree->nodes[$copy]['content']);
			}
		};
		$receipt = $this->replace();
		self::assertSame([false, false, 'uncertain'], [$receipt['backupVerified'], $receipt['verified'], $receipt['outcome']]);
	}

	/** @return array<string, array{bool, int}> whether the reported size already tells, and how many bytes are read back */
	public static function growths(): array {
		return ['reported size' => [true, 0], 'only the bytes' => [false, 16384]];
	}

	/**
	 * @param bool $reported whether the size of the file says it grew
	 * @param int $bytes most bytes of it that may leave the storage: PHP reads ahead by buffers
	 * @return void a file that grew after the write is uncertain, and is never read to its end
	 */
	#[DataProvider('growths')]
	public function testAFileThatGrewIsNotReadToItsEnd(bool $reported, int $bytes): void {
		$root = $this->createMock(Folder::class);
		$file = $this->createMock(File::class);
		$copy = $this->createMock(File::class);
		$storage = $this->createStub(\OCP\Files\Storage\IStorage::class);
		$file->method('getStorage')->willReturn($storage);
		$copy->method('getStorage')->willReturn($storage);
		$stream = fopen('php://memory', 'w+');
		fwrite($stream, str_repeat('g', 100000));
		rewind($stream);
		$read = ReadCounter::on($stream);
		$file->method('getId')->willReturn(7);
		$file->method('getEtag')->willReturn('after');
		$file->method('getSize')->willReturn($reported ? 100000 : strlen(self::BYTES));
		$file->method('fopen')->willReturn($stream);
		$copy->method('getSize')->willReturn(3);
		$copy->method('fopen')->willReturnCallback(static fn () => fopen('data://text/plain,old', 'r'));
		$root->method('get')->willReturnMap([['a.pdf', $file], ['copy.bak', $copy]]);
		$visibility = $this->createMock(FilesAccessGuard::class);
		$visibility->method('isVisible')->willReturn(true);
		$receipt = (new ReplacementReceipt($visibility, $this->createMock(NodeAccessInfo::class)))->read($root, 'alice', '/a.pdf', strlen(self::BYTES), hash('sha256', self::BYTES),
			['fileId' => 7, 'size' => 3, 'etag' => 'before'], '/copy.bak', ExpectedFile::holding($copy, 'old'), false);
		self::assertSame([true, false, 'uncertain'], [$receipt['backupVerified'], $receipt['verified'], $receipt['outcome']]);
		self::assertArrayNotHasKey('sha256', $receipt);
		self::assertLessThanOrEqual($bytes, $read->bytes);
	}

	/** @return void other bytes of the same size with the same ETag, as a second write in one second leaves them, are not the original of the plan */
	public function testChangeWithTheSameEtagAfterThePlanIsAConflict(): void {
		$state = $this->planState();
		$this->tree->nodes[self::NODE]['content'] = 'OLD CONTENT';
		try {
			$this->replace(['plan_state' => $state]);
			self::fail('Bytes nobody saw in the plan were replaced');
		} catch (ToolFailure $e) {
			self::assertStringStartsWith(CommonMessages::conflict() . ' ', $e->getMessage());
		}
		self::assertSame('OLD CONTENT', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void the plan_state of the plan confirms, only with the content of that plan, and is required */
	public function testPlanStateBindsTheContent(): void {
		$plan = (new ReplaceBase64Preview($this->receiver, $this->content, $this->limit))->plan(['path' => self::PATH, 'content_base64' => base64_encode(self::BYTES)], 'alice');
		self::assertSame($this->planState(), $plan['plan_state']);
		$this->assertRefused(null, fn () => $this->replace(['plan_state' => $plan['plan_state'], 'content_base64' => base64_encode('other')]));
		$this->assertRefused(CommonMessages::conflict(), fn () => $this->replace(['plan_state' => 'made up']));
		self::assertSame([], $this->copies(), 'refused before the copy');
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
		try {
			$this->replace(['plan_state' => null]);
			self::fail('Confirmed without the plan');
		} catch (ArgumentValidationException) {
		}
		self::assertSame('replaced', $this->replace(['plan_state' => $plan['plan_state']])['outcome']);
	}

	/** @return void without the native locking neither the plan nor the write goes on, and no copy is made */
	public function testNoNativeLockingIsARefusal(): void {
		$this->tree->fileLocking = false;
		$this->assertRefused(EditingMessages::lockingUnavailable(), fn () => $this->replace());
		$this->assertRefused(EditingMessages::lockingUnavailable(), fn () => $this->receiver->planExisting('alice', self::PATH, self::BYTES, null));
		self::assertSame([[], 'old content'], [$this->copies(), $this->tree->nodes[self::NODE]['content']]);
	}

	/** @return void a server that writes without asking the check gets an uncertain receipt that names the copy, never a success */
	public function testWriteWithoutTheCheckIsUncertain(): void {
		$this->tree->beforeWrite = function (string $path): void {
			$this->tree->writeSignal = $path !== self::NODE;
		};
		$receipt = $this->replace();
		self::assertSame([false, 'uncertain', true], [$receipt['verified'], $receipt['outcome'], $receipt['backupVerified']]);
		self::assertSame('old content', $this->tree->nodes[$this->copies()[0]]['content']);
	}

	/** @return void the original is read once for the plan, and for the write once to copy it and once under the lock */
	public function testTheOriginalIsNeverReadMoreThanNeeded(): void {
		$reads = fn (): int => count(array_keys($this->tree->opened, self::NODE, true)) + count(array_keys($this->tree->contentReads, self::NODE, true));
		$this->receiver->planExisting('alice', self::PATH, self::BYTES, null);
		self::assertSame(1, $reads());
		$old = 0;
		$this->tree->afterWrite = function (string $path) use ($reads, &$old): void {
			if ($path === self::NODE) {
				$old = $reads();
			}
		};
		$this->replace();
		self::assertSame(3, $old, 'the plan, the copy and the comparison under the lock');
	}

	/** @return void an original over the read limit is refused before it is read, by the plan and by the write */
	public function testOriginalOverTheReadLimitIsRefused(): void {
		$limit = (new FileReadLimit($this->config->mock($this)))->maxBytes();
		$this->tree->nodes[self::NODE]['size'] = $limit + 1;
		foreach ([fn () => $this->receiver->planExisting('alice', self::PATH, self::BYTES, null), fn () => $this->replace()] as $call) {
			$this->assertRefused(EditingMessages::originalTooLarge($limit), $call);
		}
		self::assertStringContainsString('files_checkout', EditingMessages::originalTooLarge($limit));
		self::assertSame([[], [], []], [$this->tree->opened, $this->tree->contentReads, $this->copies()]);
	}

	/** @return void no room for the copy and the new bytes, or a quota that filled up after the copy, is a quota refusal and never an uncertain write */
	public function testQuotaIsRefusedBeforeTheWrite(): void {
		$needed = strlen('old content') + strlen(self::BYTES);
		$this->tree->freeSpace = $needed;
		$this->assertRefused(CommonMessages::insufficientQuota(), fn () => $this->replace());
		self::assertSame([], $this->copies(), 'the copy counts before it is made');
		$this->tree->freeSpace = $needed + 1;
		$this->tree->afterWrite = function (): void {
			$this->tree->freeSpace = 1;
		};
		try {
			$this->replace();
			self::fail('The replacement ignored the quota');
		} catch (ToolFailure $e) {
			self::assertStringStartsWith(CommonMessages::insufficientQuota() . ' ', $e->getMessage());
		}
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/**
	 * The quota wrapper of Nextcloud gives no credit for the file being replaced (Quota.php of 34.0.4 and 35.0.1), so a
	 * smaller content over a nearly full quota is refused there too.
	 *
	 * @return void 512 KiB with 64 KiB free are not replaced by 256 KiB
	 */
	public function testTheReplacedFileIsNoCreditInTheQuota(): void {
		$this->tree->nodes[self::NODE]['content'] = str_repeat('o', 512 * 1024);
		$this->tree->freeSpace = 64 * 1024;
		$this->assertRefused(CommonMessages::insufficientQuota(), fn () => $this->replace(['content_base64' => base64_encode(str_repeat('n', 256 * 1024))]));
		self::assertSame([[], 512 * 1024], [$this->copies(), strlen($this->tree->nodes[self::NODE]['content'])]);
	}

	/** @return void a hidden file is refused, and one other people see asks confirm_shared first */
	public function testHiddenAndSharedFiles(): void {
		$this->tree->nodes[self::NODE]['scope'] = 'external';
		self::assertTrue($this->replace()['requiresConfirmation']);
		$this->tagged[(string)$this->tree->nodes[self::NODE]['id']] = [self::HIDDEN_TAG];
		$this->visibility->clearCache();
		$this->assertRefused(null, fn () => $this->replace(['confirm_shared' => true]));
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/**
	 * @param array<string, mixed> $extra arguments added to the confirmed call
	 * @return array<string, mixed> the decoded receipt
	 */
	private function replace(array $extra = []): array {
		$content = $extra['content_base64'] ?? base64_encode(self::BYTES);
		$result = (new ReplaceBase64Handler($this->receiver, $this->limit))->handle($extra + ['path' => self::PATH, 'content_base64' => $content, 'confirm' => true,
			'etag' => $this->tree->nodes[self::NODE]['etag'], 'plan_state' => $this->planState((string)base64_decode($content))], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param string $bytes the new content
	 * @return string the plan_state of a plan made over the file as it is now
	 */
	private function planState(string $bytes = self::BYTES): string {
		$node = $this->tree->nodes[self::NODE];
		return (new PlannedOriginal(new PlanState($this->config->mock($this))))->state('files_replace_base64', 'alice',
			['path' => self::PATH, 'fileId' => $node['id'], 'etag' => $node['etag']], [$bytes], hash('sha256', $node['content']));
	}
}
