<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Modules\Files\Presentation\{CreationMessages, FilesPlanRenderer, TransferMessages};
use OCA\Mcp\Modules\Files\Transfer\{UploadBase64Handler, UploadBase64Preview};
use OCA\Mcp\Platform\FileAccess\{InlineTransferLimit, UploadSizeLimit};
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;

/**
 * files_upload_base64: the plan has no effect and never the content; the confirmed call creates the file with a verified
 * receipt; an occupied name is never altered, not even when taken under the lock; invalid or oversized content, a hidden
 * or reserved folder and an unconfirmed shared folder write nothing.
 */
final class UploadBase64FlowTest extends TransferFlowTestCase {
	use ReadsWriteOutcome;

	private const PATH = '/Documentos/New.pdf';
	private const NODE = '/alice/files/Documentos/New.pdf';

	/** @return void path, folder, decoded size, detected type and hash, without content or effect */
	public function testPlanHasNoEffectAndNoContent(): void {
		$before = $this->tree->nodes;
		$plan = $this->plan64();
		self::assertSame($before, $this->tree->nodes);
		self::assertSame(['files_upload_base64', self::PATH, 'New.pdf', '/Documentos', strlen(self::BYTES), 'application/pdf', hash('sha256', self::BYTES), 524288],
			[$plan['action'], $plan['path'], $plan['name'], $plan['folder'], $plan['size'], $plan['detectedType'], $plan['sha256'], $plan['maxBytes']]);
		self::assertSame(array_keys(TransferPlanSamples::upload()), array_keys($plan), 'the readability sample keeps the real keys');
		$text = (string)FilesPlanRenderer::render('files_upload_base64', $plan);
		self::assertStringContainsString('New.pdf', $text);
		self::assertStringContainsString('application/pdf', $text);
		self::assertStringContainsString(TransferMessages::planUpload(), $text);
		$this->assertNoContent($plan);
		$this->assertNoContent($text);
	}

	/** @return void the exact bytes are created and read back */
	public function testConfirmedCreationIsVerified(): void {
		$receipt = $this->upload();
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
		self::assertSame(['saved', true, strlen(self::BYTES), hash('sha256', self::BYTES), $this->tree->nodes[self::NODE]['id'], $this->tree->nodes[self::NODE]['etag']],
			[$receipt['outcome'], $receipt['verified'], $receipt['size'], $receipt['sha256'], $receipt['fileId'], $receipt['etag']]);
	}

	/** @return void an existing file refuses the plan and the write, and keeps its bytes */
	public function testOccupiedNameIsRefused(): void {
		$this->tree->addFile(self::NODE, 'theirs', 'application/pdf');
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->plan64());
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->upload());
		self::assertSame('theirs', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a name taken while the lock is acquired is never overwritten */
	public function testNameTakenUnderTheLockIsRefused(): void {
		$this->tree->beforeCreate = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->addFile(self::NODE, 'raced', 'application/pdf');
			}
		};
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->upload());
		self::assertSame('raced', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void spaced or malformed base64 refuses both the plan and the write */
	public function testInvalidContentWritesNothing(): void {
		foreach ([chunk_split(base64_encode(self::BYTES), 8), ' ' . base64_encode(self::BYTES), rtrim(base64_encode('ab'), '=')] as $content) {
			$this->assertRefused(TransferMessages::invalidBase64(), fn () => $this->plan64($content));
			$this->assertRefused(TransferMessages::invalidBase64(), fn () => $this->upload(['content_base64' => $content]));
		}
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
	}

	/** @return void the default, the administrator value and the checkout limit each refuse one byte more */
	public function testLimitIsRespected(): void {
		$over = fn (int $limit) => $this->assertRefused(TransferMessages::tooLargeToReceive($limit),
			fn () => $this->upload(['content_base64' => base64_encode(str_repeat('x', $limit + 1))]));
		$over(524288);
		$this->config->app['mcp'][InlineTransferLimit::KEY] = '1000';
		$over(1000);
		$this->config->app['mcp'][UploadSizeLimit::KEY] = '500';
		$over(500);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		self::assertSame(500, $this->upload(['content_base64' => base64_encode(str_repeat('x', 500))])['size']);
	}

	/** @return void a hidden folder and the backup folder are refused */
	public function testExcludedAndProtectedFoldersAreRefused(): void {
		$this->tree->addFolder('/alice/files/MCP backups');
		$this->assertRefused(null, fn () => $this->plan64(path: '/MCP backups/New.pdf'));
		$this->assertRefused(null, fn () => $this->upload(['path' => '/MCP backups/New.pdf']));
		$this->tagged[(string)$this->tree->nodes['/alice/files/Documentos']['id']] = [self::HIDDEN_TAG];
		$this->assertRefused(null, fn () => $this->plan64());
		$this->assertRefused(null, fn () => $this->upload());
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		self::assertArrayNotHasKey('/alice/files/MCP backups/New.pdf', $this->tree->nodes);
	}

	/** @return void a folder other people see asks confirm_shared before writing */
	public function testSharedFolderAsksForItsOwnConfirmation(): void {
		$this->tree->nodes['/alice/files/Documentos']['scope'] = 'external';
		self::assertTrue($this->plan64()['requiresSharedConfirmation']);
		self::assertTrue($this->upload()['requiresConfirmation']);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		self::assertSame('saved', $this->upload(['confirm_shared' => true])['outcome']);
	}

	/** @return void bytes that are not the ones sent are uncertain, never saved */
	public function testContentChangedAfterTheWriteIsUncertain(): void {
		$this->tree->afterWrite = $this->tree->afterCreate = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->nodes[self::NODE]['content'] = strrev(self::BYTES);
			}
		};
		$receipt = self::incompleteAnswer(fn (): array => $this->upload());
		self::assertSame(['uncertain', false], [$receipt['outcome'], $receipt['verified']]);
	}

	/**
	 * @param string|null $content encoded content, the sample by default
	 * @param string $path destination
	 * @return array<string, mixed> the plan
	 */
	private function plan64(?string $content = null, string $path = self::PATH): array {
		return (new UploadBase64Preview($this->receiver, $this->content, $this->limit))
			->plan(['path' => $path, 'content_base64' => $content ?? base64_encode(self::BYTES)], 'alice');
	}

	/**
	 * @param array<string, mixed> $extra arguments added to the confirmed call
	 * @return array<string, mixed> the decoded receipt
	 */
	private function upload(array $extra = []): array {
		$result = (new UploadBase64Handler($this->receiver, $this->limit))
			->handle($extra + ['path' => self::PATH, 'content_base64' => base64_encode(self::BYTES), 'confirm' => true], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
