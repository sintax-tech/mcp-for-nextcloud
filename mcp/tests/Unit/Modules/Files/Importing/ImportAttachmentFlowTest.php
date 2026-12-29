<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Importing\{DownloadedAttachment, ImportAttachmentHandler, ImportAttachmentPreview};
use OCA\Mcp\Modules\Files\Presentation\{CreationMessages, FilesPlanRenderer, ImportMessages};
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/**
 * files_import_attachment: the plan has no effect and no link; the confirmed call downloads once and creates the file
 * with a verified receipt; a failed download creates nothing; an occupied name is never altered, whether taken before
 * the plan or while the bytes arrive; a hidden folder and a grant revoked during the download refuse without writing.
 */
final class ImportAttachmentFlowTest extends AttachmentFlowTestCase {
	/** Destination of the tests. */
	private const PATH = '/Documentos/Contract.pdf';
	/** Its absolute path in the fake tree. */
	private const NODE = '/alice/files/Documentos/Contract.pdf';

	/** @return void the plan shows destination, name, declared type and limit, and downloads nothing */
	public function testPlanHasNoEffect(): void {
		$before = $this->tree->nodes;
		$plan = (new ImportAttachmentPreview($this->admission, $this->destination))->plan(['file' => self::FILE, 'path' => self::PATH], 'alice');
		self::assertSame(0, $this->requests);
		self::assertSame($before, $this->tree->nodes);
		self::assertSame(['files_import_attachment', self::PATH, 'Contract.pdf', '/Documentos'], [$plan['action'], $plan['path'], $plan['name'], $plan['folder']]);
		self::assertSame(['host' => 'files.oaiusercontent.com', 'fileName' => 'Contract.pdf', 'mimeType' => 'application/pdf'], $plan['attachment']);
		self::assertSame(20 * 1024 * 1024, $plan['maxBytes']);
		$this->assertNoLink($plan);
		self::assertSame(array_keys(AttachmentPlanSamples::import()), array_keys($plan), 'the readability sample keeps the real keys');
		$text = (string)FilesPlanRenderer::render('files_import_attachment', $plan);
		self::assertStringContainsString('Contract.pdf', $text);
		self::assertStringContainsString(ImportMessages::planImport(), $text);
		$this->assertNoLink($text);
	}

	/** @return void the confirmed call downloads once and creates the file, read back with bytes, size, id and ETag */
	public function testConfirmedImportCreatesTheVerifiedFile(): void {
		$receipt = $this->import();
		self::assertSame(1, $this->requests);
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
		self::assertSame('saved', $receipt['outcome']);
		self::assertTrue($receipt['verified']);
		self::assertSame(strlen(self::BYTES), $receipt['size']);
		self::assertSame(hash('sha256', self::BYTES), $receipt['sha256']);
		self::assertSame($this->tree->nodes[self::NODE]['id'], $receipt['fileId']);
		self::assertSame($this->tree->nodes[self::NODE]['etag'], $receipt['etag']);
		\OCA\Mcp\Tests\Unit\Contract\Oracle\GoldenFile::assertMatches($this,
			__DIR__ . '/../../../Contract/effects/activity.files-import-attachment.json',
			['tool' => 'files_import_attachment', 'receipt' => $receipt]);
		$this->assertNoLink($receipt);
	}

	/** A confirmed import refuses to create a node without native locking. */
	public function testConfirmedImportRefusesWithoutNativeFileLocking(): void {
		$this->config->system['filelocking.enabled'] = false;
		$this->assertRefused(CreationMessages::lockingUnavailable(), fn () => $this->import());
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		self::assertSame([], $this->tree->hookSignals);
	}

	/** @return void a new shared confirmation releases the downloaded stream without creating a file */
	public function testSharedConfirmationAfterDownloadClosesTheStream(): void {
		$target = $this->destination->inspect('alice', self::PATH);
		$stream = fopen('php://temp', 'w+b');
		$result = $this->destination->createFrom('alice', self::PATH, function () use ($stream): DownloadedAttachment {
			$this->tree->nodes['/alice/files/Documentos']['scope'] = 'external';
			return new DownloadedAttachment($stream, 0, hash('sha256', ''));
		}, false, $target['folderId']);
		self::assertTrue($result['requiresConfirmation']);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		self::assertFalse(is_resource($stream));
	}

	/** @return void a failed or oversized download creates no node */
	public function testFailedDownloadCreatesNothing(): void {
		$this->status = 403;
		$this->assertRefused(ImportMessages::downloadFailed(), fn () => $this->import());
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		$this->status = 200;
		$this->config->app['mcp'][\OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings::MAX_BYTES_KEY] = '10';
		$this->assertRefused(ImportMessages::tooLarge(10), fn () => $this->import());
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
	}

	/** @return void a name taken before the plan is refused before any download, and its content is untouched */
	public function testOccupiedNameIsRefusedWithoutDownload(): void {
		$this->tree->addFile(self::NODE, 'theirs', 'application/pdf');
		$this->assertRefused(CreationMessages::fileExists(), fn () => (new ImportAttachmentPreview($this->admission, $this->destination))->plan(['file' => self::FILE, 'path' => self::PATH], 'alice'));
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->import());
		self::assertSame(0, $this->requests);
		self::assertSame('theirs', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a name another client takes while the bytes arrive is never altered: the write is refused */
	public function testNameTakenDuringTheDownloadIsNeverAltered(): void {
		$this->during = function (): void {
			$this->tree->addFile(self::NODE, 'written meanwhile', 'application/pdf');
		};
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->import());
		self::assertSame(1, $this->requests);
		self::assertSame('written meanwhile', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a file another client creates in the instant before Nextcloud creates ours is not overwritten */
	public function testNameTakenAtTheCreationIsNeverAltered(): void {
		$this->tree->beforeCreate = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->addFile(self::NODE, 'raced', 'application/pdf');
			}
		};
		$this->assertRefused(CreationMessages::fileExists(), fn () => $this->import());
		self::assertSame('raced', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void a hidden destination folder is the generic refusal, before any download */
	public function testHiddenFolderIsRefusedBeforeTheDownload(): void {
		$this->tagged[(string)$this->tree->nodes['/alice/files/Documentos']['id']] = [self::HIDDEN_TAG];
		try {
			$this->import();
			self::fail('Imported into a hidden folder');
		} catch (ToolFailure $e) {
			self::assertContains($e->getMessage(), [CreationMessages::createFolderMissing(), CommonMessages::notFound()]);
		}
		self::assertSame(0, $this->requests);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
	}

	/** @return void a grant revoked while the bytes arrive refuses the write, and nothing is created */
	public function testGrantRevokedDuringTheDownloadWritesNothing(): void {
		$this->during = function (): void {
			$this->sharePolicy->setGrant('alice', 'files', 'import_url', false);
		};
		$this->assertRefused(null, fn () => $this->import());
		self::assertSame(1, $this->requests);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
	}

	/** @return void the Files policy snapshot must still be current before committing the download */
	public function testOtherPolicyChangeDuringTheDownloadWritesNothing(): void {
		$this->during = function (): void {
			$this->sharePolicy->setGrant('alice', 'files', 'move', true);
		};
		$this->expectException(\OCA\Mcp\Access\Policy\PolicyUnavailable::class);
		try {
			$this->sharePolicy->within('alice', fn () => $this->import());
		} finally {
			self::assertSame(1, $this->requests);
			self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
		}
	}

	/** @return void removing one origin keeps other origins enabled and still stops the write */
	public function testOriginRemovedDuringTheDownloadWritesNothing(): void {
		$this->during = function (): void {
			$this->config->app['mcp'][\OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings::HOSTS_KEY] = '["other.example"]';
		};
		$this->assertRefused('The attachment host files.oaiusercontent.com is not allowed. An administrator can allow this host in Settings. Nothing was written.', fn () => $this->import());
		self::assertSame(1, $this->requests);
		self::assertArrayNotHasKey(self::NODE, $this->tree->nodes);
	}

	/** @return void without files.create the admission refuses before planning or downloading */
	public function testMissingCreateGrantRefusesBeforeAnything(): void {
		$this->sharePolicy->setGrant('alice', 'files', 'create', false);
		$this->assertRefused(null, fn () => (new ImportAttachmentPreview($this->admission, $this->destination))->plan(['file' => self::FILE, 'path' => self::PATH], 'alice'));
		$this->assertRefused(null, fn () => $this->import());
		self::assertSame(0, $this->requests);
	}

	/** @return void imports turned off by the administrator refuse before anything */
	public function testImportsOffRefuseBeforeAnything(): void {
		$this->config->app['mcp'][\OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings::ENABLED_KEY] = 'no';
		$this->assertRefused(ImportMessages::unavailable(), fn () => $this->import());
		self::assertSame(0, $this->requests);
	}

	/** @param bool $shared whether to confirm writing to a share @return array<string, mixed> the decoded receipt */
	private function import(bool $shared = false): array {
		$args = ['file' => self::FILE, 'path' => self::PATH, 'confirm' => true];
		$result = (new ImportAttachmentHandler($this->admission, $this->destination))->handle($args + ($shared ? ['confirm_shared' => true] : []), 'alice');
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
	/** A download denial during read-back suppresses the digest of a newly created destination. */
	public function testImportReceiptOmitsDigestWhenDestinationDoesNotAllowDownload(): void {
		$this->tree->afterOpen = function (string $path): void {
			if ($path === self::NODE) {
				$this->tree->nodes[$path]['scope'] = 'shared';
				$this->tree->nodes[$path]['download'] = false;
			}
		};

		$receipt = $this->import();
		self::assertSame('created', $receipt['outcome']);
		self::assertFalse($receipt['verified']);
		self::assertSame(CreationMessages::createdWithoutDigest(), $receipt['message']);
		self::assertArrayNotHasKey('sha256', $receipt);
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
	}


	/** An editable no-download folder accepts the new file without opening it to compute a digest. */
	public function testRestrictedDestinationIsCreatedWithoutOpeningItsContent(): void {
		$flags = ['scope' => 'shared', 'storageId' => 'received', 'download' => false];
		$this->tree->nodes[dirname(self::NODE)] = $flags + $this->tree->nodes[dirname(self::NODE)];
		$this->tree->afterWrite = function (string $path) use ($flags): void {
			$this->tree->nodes[$path] = $flags + $this->tree->nodes[$path];
		};

		$receipt = $this->import(shared: true);
		self::assertSame('created', $receipt['outcome']);
		self::assertFalse($receipt['verified']);
		self::assertSame(CreationMessages::createdWithoutDigest(), $receipt['message']);
		self::assertSame($this->tree->nodes[self::NODE]['id'], $receipt['fileId']);
		self::assertSame(self::PATH, $receipt['path']);
		self::assertArrayNotHasKey('sha256', $receipt);
		self::assertNotContains(self::NODE, $this->tree->opened);
		self::assertSame(self::BYTES, $this->tree->nodes[self::NODE]['content']);
		self::assertSame(1, $this->requests);
	}

	/** Download restrictions do not make a mismatched destination a confirmed creation. */
	public function testRestrictedDestinationWithWrongSizeRemainsUncertain(): void {
		$this->tree->afterWrite = function (string $path): void {
			$this->tree->nodes[$path] = ['scope' => 'shared', 'download' => false, 'size' => 1] + $this->tree->nodes[$path];
		};
		$receipt = $this->import();
		self::assertSame('uncertain', $receipt['outcome']);
		self::assertArrayNotHasKey('sha256', $receipt);
		self::assertNotContains(self::NODE, $this->tree->opened);
	}

}
