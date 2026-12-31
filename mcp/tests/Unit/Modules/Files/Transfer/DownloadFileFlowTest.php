<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Hashing\{HashableFile, HashFileHandler};
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Modules\Files\Tools\DownloadFile;
use OCA\Mcp\Modules\Files\Transfer\{DownloadFileHandler, FileSender};
use OCA\Mcp\Platform\FileAccess\{CommonMessages, InlineTransferLimit};
use OCP\Files\{File, Folder, IRootFolder};
use OCP\Files\Storage\{ISharedStorage, IStorage};
use OCP\Share\{IAttributes, IShare};

/**
 * files_download: the exact bytes as an embedded resource with the hash files_hash gives, the size limit before the file
 * is opened, and nothing from a hidden, missing, changed or download-disabled file.
 */
final class DownloadFileFlowTest extends TransferFlowTestCase {
	private const PATH = '/Documentos/Contrato é 1.pdf';
	private const NODE = '/alice/files/Documentos/Contrato é 1.pdf';

	/** Adds the file. */
	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFile(self::NODE, self::BYTES, 'application/pdf');
	}

	/** @return void blob, type and URI of the resource, after a metadata text that matches files_hash */
	public function testReturnsTheExactBytes(): void {
		$content = $this->download(self::PATH)['content'];
		self::assertSame(['type' => 'resource', 'resource' => ['uri' => 'nc://files/Documentos/Contrato%20%C3%A9%201.pdf',
			'mimeType' => 'application/pdf', 'blob' => base64_encode(self::BYTES)]], $content[1]);
		$metadata = json_decode($content[0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$hash = (new HashFileHandler($this->context(), new HashableFile($this->visibility)))->handle(['path' => self::PATH], 'alice');
		self::assertSame(['path' => self::PATH, 'size' => strlen(self::BYTES), 'etag' => $this->tree->nodes[self::NODE]['etag'], 'mimeType' => 'application/pdf',
			'sha256' => $hash['structuredContent']['hashes']['sha256']['value']], $metadata);
	}

	/** @return void a file at the limit is returned and one byte more is refused */
	public function testLimit(): void {
		$this->config->app['mcp'][InlineTransferLimit::KEY] = (string)strlen(self::BYTES);
		self::assertCount(2, $this->download(self::PATH)['content']);
		$this->config->app['mcp'][InlineTransferLimit::KEY] = (string)(strlen(self::BYTES) - 1);
		$this->assertRefused(TransferMessages::tooLargeToSend(strlen(self::BYTES), strlen(self::BYTES) - 1), fn () => $this->download(self::PATH));
	}

	/** @return void sizes that round to the same text are shown in bytes */
	public function testCloseSizesAreToldApart(): void {
		$message = TransferMessages::tooLargeToSend(524289, 524288);
		self::assertStringContainsString('524289 B', $message);
		self::assertStringContainsString('524288 B', $message);
		self::assertStringNotContainsString(' B ', TransferMessages::tooLargeToSend(1048576, 524288));
	}

	/** @return void a file that grew after its admission is read at most one byte past the admitted size */
	public function testReadStopsPastTheAdmittedSize(): void {
		$content = new \ReflectionMethod(FileSender::class, 'content');
		$file = $this->createMock(File::class);
		$file->method('fopen')->willReturnCallback(static fn () => fopen('data://text/plain,' . str_repeat('a', 100), 'r'));
		self::assertSame('aaaa', $content->invoke(null, $file, 3));
	}

	/** @return void hidden, missing and folder paths give nothing */
	public function testHiddenMissingAndFolder(): void {
		$this->assertRefused(CommonMessages::notFound(), fn () => $this->download('/missing.pdf'));
		$this->assertRefused(CommonMessages::notAFile(), fn () => $this->download('/Documentos'));
		$this->tagged[(string)$this->tree->nodes[self::NODE]['id']] = [self::HIDDEN_TAG];
		$this->visibility->clearCache();
		$this->assertRefused(CommonMessages::notFound(), fn () => $this->download(self::PATH));
	}

	/** @return void a change between the read and the second admission hands no bytes out */
	public function testChangedDuringTheRead(): void {
		$resolutions = 0;
		$this->tree->beforeGet = function (string $path) use (&$resolutions): void {
			if ($path === self::NODE && ++$resolutions === 2) {
				$this->tree->nodes[self::NODE]['etag'] = 'changed';
			}
		};
		$this->assertRefused(TransferMessages::changedDuringRead(), fn () => $this->download(self::PATH));
	}

	/** @return void permission lost during a read suppresses the binary reply */
	public function testDownloadPermissionIsCheckedAgainAfterReading(): void {
		$this->tree->nodes[self::NODE] = ['scope' => 'shared', 'download' => true] + $this->tree->nodes[self::NODE];
		$this->tree->afterOpen = function (string $path): void {
			$this->tree->nodes[$path]['download'] = false;
		};

		$this->assertRefused('Downloading the contents of this item is not allowed.', fn () => $this->download(self::PATH));
		self::assertSame([self::NODE], $this->tree->opened);
	}

	/** @return void a received share follows its download permission; without a readable share it is refused */
	public function testShareWithoutDownloadPermission(): void {
		foreach ([[true, true], [null, true], [false, false]] as [$permission, $allowed]) {
			$attributes = $this->createMock(IAttributes::class);
			$attributes->method('getAttribute')->with('permissions', 'download')->willReturn($permission);
			$share = $this->createMock(IShare::class);
			$share->method('getAttributes')->willReturn($attributes);
			$storage = $this->createMock(ISharedStorage::class);
			$storage->method('getShare')->willReturn($share);
			self::assertSame($allowed, $this->delivers($storage), json_encode($permission));
		}
		self::assertFalse($this->delivers($this->createMock(IStorage::class)));
	}

	/**
	 * @param IStorage $storage a storage that says it is a received share
	 * @return bool whether the bytes were delivered; a refusal never opens the file
	 */
	private function delivers(IStorage $storage): bool {
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ISharedStorage::class);
		$file = $this->createMock(File::class);
		$opened = 0;
		foreach (['getId' => 7, 'getEtag' => 'e', 'getMTime' => 1, 'getSize' => 3, 'getMimetype' => 'text/plain', 'isReadable' => true, 'getPath' => '/alice/files/s.txt', 'getStorage' => $storage] as $method => $value) {
			$file->method($method)->willReturn($value);
		}
		$file->method('fopen')->willReturnCallback(static function () use (&$opened) {
			$opened++;
			return fopen('data://text/plain,abc', 'r');
		});
		$root = $this->createMock(Folder::class);
		$root->method('get')->willReturn($file);
		$root->method('getById')->willReturn([$file]);
		$root->method('getRelativePath')->willReturn('/s.txt');
		$root->method('isReadable')->willReturn(true);
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$guard = $this->createMock(\OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class);
		$guard->method('isVisible')->willReturn(true);
		try {
			return (new FileSender(new FilesCallContext($roots), new HashableFile($guard)))->read('alice', '/s.txt', 10)['bytes'] === 'abc';
		} catch (\OCA\Mcp\Mcp\Tools\Results\ToolFailure $e) {
			self::assertSame('Downloading the contents of this item is not allowed.', $e->getMessage());
			self::assertSame(0, $opened);
			return false;
		}
	}

	/** @return FilesCallContext alice's fake tree behind the real scope admission */
	private function context(): FilesCallContext {
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($this->tree->rootFolder());
		return new FilesCallContext($roots, $this->visibility);
	}

	/**
	 * @param string $path path asked
	 * @return array<string, mixed> the tool result
	 */
	private function download(string $path): array {
		$tool = new DownloadFile(new DownloadFileHandler(new FileSender($this->context(), new HashableFile($this->visibility)), $this->limit));
		return $tool->execute(['path' => $path], new ToolContext('alice', false));
	}
}
