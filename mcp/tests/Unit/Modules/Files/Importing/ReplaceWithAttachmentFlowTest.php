<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\{ReplaceWithAttachmentHandler, ReplaceWithAttachmentPreview};
use OCA\Mcp\Modules\Files\Presentation\{FilesPlanRenderer, ImportMessages};
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;

/**
 * files_replace_with_attachment, through the protected replacement of Files: the plan has no effect and no link; the
 * confirmed call downloads once, keeps a verified pre-write copy and the file id, and reads the bytes back; a failed
 * download leaves the file and its copies untouched; a file changed while the bytes arrive is refused by its ETag; a
 * stale etag argument refuses before any download.
 */
final class ReplaceWithAttachmentFlowTest extends AttachmentFlowTestCase {
	use ReadsWriteOutcome;

	/** File replaced by the tests. */
	private const PATH = '/Documentos/Contract.pdf';
	/** Its absolute path in the fake tree. */
	private const NODE = '/alice/files/Documentos/Contract.pdf';

	/** Adds the existing file. */
	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFile(self::NODE, 'old content', 'application/pdf');
	}

	/** @return void the plan names the file, its copy and the attachment, and downloads or copies nothing */
	public function testPlanHasNoEffect(): void {
		$before = $this->tree->nodes;
		$plan = (new ReplaceWithAttachmentPreview($this->admission, $this->replacement))->plan(['file' => self::FILE, 'path' => self::PATH], 'alice');
		self::assertSame(0, $this->requests);
		self::assertSame($before, $this->tree->nodes);
		self::assertSame('files_replace_with_attachment', $plan['action']);
		self::assertSame($this->tree->nodes[self::NODE]['id'], $plan['replaces']['fileId']);
		self::assertSame(['host' => 'files.oaiusercontent.com', 'fileName' => 'Contract.pdf', 'mimeType' => 'application/pdf'], $plan['attachment']);
		$this->assertNoLink($plan);
		self::assertSame(array_keys(AttachmentPlanSamples::replace()), array_keys($plan), 'the readability sample keeps the real keys');
		$text = (string)FilesPlanRenderer::render('files_replace_with_attachment', $plan);
		self::assertStringContainsString(ImportMessages::planReplace(), $text);
		$this->assertNoLink($text);
	}

	/** @return void the confirmed call replaces the bytes, keeps the id and a verified copy, and reads everything back */
	public function testConfirmedReplacementIsVerified(): void {
		$id = $this->tree->nodes[self::NODE]['id'];
		$receipt = $this->replace();
		self::assertSame(1, $this->requests);
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
		self::assertSame('replaced', $receipt['outcome']);
		self::assertTrue($receipt['verified']);
		self::assertSame($id, $receipt['fileId']);
		self::assertSame(strlen(self::BYTES), $receipt['size']);
		self::assertSame(hash('sha256', self::BYTES), $receipt['sha256']);
		self::assertCount(1, $this->copies());
		self::assertSame('old content', $this->tree->nodes[$this->copies()[0]]['content']);
		\OCA\Mcp\Tests\Unit\Contract\Oracle\GoldenFile::assertMatches($this,
			__DIR__ . '/../../../Contract/effects/activity.files-replace-with-attachment.json',
			['tool' => 'files_replace_with_attachment', 'receipt' => $receipt]);
		$this->assertNoLink($receipt);
	}

	/** @return void bytes that are not the downloaded ones are uncertain, never replaced */
	public function testContentChangedAfterTheWriteIsUncertain(): void {
		$this->tree->afterWrite = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->nodes[self::NODE]['content'] = strrev(self::BYTES);
			}
		};
		$receipt = self::incompleteAnswer(fn (): array => $this->replace());
		self::assertSame(['uncertain', false], [$receipt['outcome'], $receipt['verified']]);
	}

	/** @return void a failed download leaves the file as it was, with no copy made */
	public function testFailedDownloadTouchesNothing(): void {
		$this->status = 404;
		$this->assertRefused(ImportMessages::downloadFailed(), fn () => $this->replace());
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
		self::assertSame([], $this->copies());
	}

	/** @return void a file changed by another client while the bytes arrive is refused by its ETag, keeping their change */
	public function testFileChangedDuringTheDownloadIsRefused(): void {
		$this->during = function (): void {
			$this->tree->nodes[self::NODE]['content'] = 'their edit';
			$this->tree->nodes[self::NODE]['etag'] .= '-theirs';
		};
		$this->assertRefused(null, fn () => $this->replace());
		self::assertSame('their edit', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a stale etag argument refuses before any download */
	public function testStaleEtagRefusesBeforeTheDownload(): void {
		$this->assertRefused(null, fn () => $this->replace(['etag' => 'stale']));
		self::assertSame(0, $this->requests);
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a confirmed replacement without the planned ETag must not download or write */
	public function testMissingEtagRefusesBeforeTheDownload(): void {
		$this->assertRefused(null, fn () => $this->replace(['etag' => null]));
		self::assertSame(0, $this->requests);
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void without files.edit the admission refuses before anything */
	public function testMissingEditGrantRefusesBeforeAnything(): void {
		$this->sharePolicy->setGrant('alice', 'files', 'edit', false);
		$this->assertRefused(null, fn () => $this->replace());
		self::assertSame(0, $this->requests);
		self::assertSame('old content', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a hidden file is refused before any download */
	public function testHiddenFileIsRefusedBeforeTheDownload(): void {
		$this->tagged[(string)$this->tree->nodes[self::NODE]['id']] = [self::HIDDEN_TAG];
		$this->assertRefused(null, fn () => $this->replace());
		self::assertSame(0, $this->requests);
	}

	/**
	 * @param array<string, mixed> $extra arguments added to the confirmed call
	 * @return array<string, mixed> the decoded receipt
	 */
	private function replace(array $extra = []): array {
		$result = (new ReplaceWithAttachmentHandler($this->admission, $this->replacement))->handle($extra + [
			'file' => self::FILE, 'path' => self::PATH, 'confirm' => true, 'etag' => $this->tree->nodes[self::NODE]['etag'],
		], 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param string|null $message the expected refusal, null for any
	 * @param callable $call the call that must refuse
	 * @return void the refusal never contains the link
	 */
	private function assertRefused(?string $message, callable $call): void {
		try {
			$call();
			self::fail('The call succeeded');
		} catch (ToolFailure $e) {
			if ($message !== null) {
				self::assertSame($message, $e->getMessage());
			}
			$this->assertNoLink($e->getMessage());
		}
	}
}
