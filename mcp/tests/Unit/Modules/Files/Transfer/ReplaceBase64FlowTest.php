<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Confirmation\PlanRenderer;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Presentation\{FilesMessages, FilesPlanRenderer, TransferMessages};
use OCA\Mcp\Modules\Files\Transfer\{ReplaceBase64Handler, ReplaceBase64Preview};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;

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

	/** @return void a copy with the size of the original but other bytes is not a copy: nothing is written */
	public function testCopyWithOtherBytesStopsTheReplacement(): void {
		$this->tree->afterWrite = function (string $path): void {
			if ($path !== self::NODE) {
				$this->tree->nodes[$path]['content'] = strrev($this->tree->nodes[$path]['content']);
			}
		};
		$this->assertRefused(FilesMessages::backupFailed(), fn () => $this->replace());
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a copy changed after it was made is reported, never as verified */
	public function testCopyChangedMeanwhileIsUncertain(): void {
		$this->tree->beforeWrite = function (string $path): void {
			if ($path === self::NODE) {
				$copy = $this->copies()[0];
				$this->tree->nodes[$copy]['content'] = strrev($this->tree->nodes[$copy]['content']);
			}
		};
		$receipt = $this->replace();
		self::assertSame([false, false, 'uncertain'], [$receipt['backupVerified'], $receipt['verified'], $receipt['outcome']]);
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
		$result = (new ReplaceBase64Handler($this->receiver, $this->limit))->handle($extra + ['path' => self::PATH,
			'content_base64' => base64_encode(self::BYTES), 'confirm' => true, 'etag' => $this->tree->nodes[self::NODE]['etag']], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
