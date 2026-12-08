<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Presentation\CheckoutMessages;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;

/**
 * Issue #65: files_upload accepts the file object a chat host attaches to the conversation (the
 * `openai/fileParams` shape), and the server downloads the download_url itself and writes the file, so clients
 * that cannot perform a second HTTP request (ChatGPT, sandboxed Mistral clients) can still save binary files.
 * files_read with as_file answers the other direction the same way: raw bytes inline, no download URL.
 *
 * Both directions reuse the existing limits: the upload limit for the server-side download, the read ceiling for
 * the inline bytes. No new permission exists: the import is the files create grant of files_upload, the binary
 * read is the files read grant of files_read.
 */
final class FilesImportTest extends FilesToolsTestCase {
	private const URL = 'https://files.example.net/some/attachment.pdf?sig=abc';

	/** @return array{download_url:string, file_id:string, mime_type:string, file_name:string} a file object as a host sends it */
	private function file(): array {
		return ['download_url' => self::URL, 'file_id' => 'file-123', 'mime_type' => 'application/pdf', 'file_name' => 'relatorio.pdf'];
	}

	public function testFilesUploadDeclaresTheFileParamAndAdvertisesItAsAnOpenaiFileParam(): void {
		$definitions = array_column($this->module->definitions(), null, 'name');
		$upload = $definitions['files_upload'];
		$this->assertSame(['openai/fileParams' => ['file']], $upload['_meta']);
		$file = $upload['inputSchema']['properties']['file'];
		$this->assertSame('object', $file['type']);
		$this->assertSame(['download_url', 'file_id'], $file['required']);
		$this->assertSame(['download_url', 'file_id', 'mime_type', 'file_name'], array_keys($file['properties']));
		$this->assertFalse($file['additionalProperties']);
		$this->assertArrayNotHasKey('_meta', $definitions['files_read'], 'a tool without extension metadata publishes none');
	}

	/** The file object must carry download_url and file_id; anything else is an argument error. */
	public function testTheFileObjectNeedsDownloadUrlAndFileId(): void {
		foreach ([['file_id' => 'x'], ['download_url' => self::URL], ['download_url' => self::URL, 'file_id' => 'x', 'extra' => 1]] as $file) {
			try {
				$this->plan('files_upload', ['path' => '/novo.pdf', 'file' => $file]);
				$this->fail('files_upload accepted an incomplete file object');
			} catch (ArgumentValidationException) {
			}
		}
		$this->assertSame([], $this->fetched);
	}

	/** The plan of an import describes the source without fetching it or echoing the URL, and mints no link. */
	public function testTheImportPlanDescribesTheSourceWithoutFetchingOrMinting(): void {
		$plan = $this->plan('files_upload', ['path' => '/Documentos/relatorio.pdf', 'file' => $this->file()]);

		$this->assertSame('files_upload', $plan['action']);
		$this->assertSame('/Documentos/relatorio.pdf', $plan['path']);
		$this->assertSame(['file_id' => 'file-123', 'mime_type' => 'application/pdf', 'file_name' => 'relatorio.pdf'], $plan['import']);
		$this->assertStringNotContainsString(self::URL, json_encode($plan), 'the signed URL is never echoed');
		$this->assertSame(CheckoutService::DEFAULT_MAX_BYTES, $plan['uploadMaxBytes']);
		$this->assertSame(CreationMessages::planImport(), $plan['message']);
		$this->assertSame([], $this->fetched, 'a plan never downloads');
		$this->assertNull($this->store->ofKind(\OCA\Mcp\Modules\Files\Checkout\CheckoutToken::KIND_CREATE), 'a plan never mints a link');
		$this->assertSame([], $this->tree->ops);
	}

	/** Confirmed: the server downloads the bytes once, without redirects, and writes the new file. */
	public function testTheConfirmedImportDownloadsTheBytesAndWritesTheFile(): void {
		$bytes = "%PDF-1.4 fake\n\x00\x01\x02";
		$this->httpAnswers[self::URL] = $bytes;

		$out = $this->json('files_upload', ['path' => '/Documentos/relatorio.pdf', 'file' => $this->file()]);

		$this->assertSame([self::URL], $this->fetched);
		$this->assertFalse($this->lastHttpOptions['allow_redirects']);
		$this->assertTrue($this->lastHttpOptions['stream']);
		$this->assertSame(['path', 'size', 'etag', 'fileId', 'access'], array_keys($out));
		$this->assertSame(strlen($bytes), $out['size']);
		$this->assertSame($bytes, $this->tree->nodes['/alice/files/Documentos/relatorio.pdf']['content']);
		$this->assertSame(['create /alice/files/Documentos/relatorio.pdf', 'write /alice/files/Documentos/relatorio.pdf'], $this->tree->ops);
		$this->assertNull($this->store->ofKind(\OCA\Mcp\Modules\Files\Checkout\CheckoutToken::KIND_CREATE), 'the import mints no upload link');
	}

	/** An existing name is refused even when a file object is attached: the import never overwrites. */
	public function testAnExistingNameIsRefusedEvenWithAFileObject(): void {
		$this->assertSame(CreationMessages::fileExists(), $this->failure('files_upload', ['path' => '/Documentos/ata.md', 'file' => $this->file()]));
		$this->assertSame([], $this->fetched, 'no download starts for a taken name');
		$this->assertSame("# Ata\nol\u{e1}", $this->tree->nodes['/alice/files/Documentos/ata.md']['content']);
	}

	/** Only a plain HTTPS URL without credentials is accepted; anything else is refused before any request. */
	public function testAnUnacceptableSourceUrlIsRefusedWithoutAnyRequest(): void {
		foreach (['http://files.example.net/f', 'https://user:pass@files.example.net/f', 'ftp://files.example.net/f', 'https://', 'not a url'] as $url) {
			$file = ['download_url' => $url, 'file_id' => 'file-123'];
			$this->assertSame(CreationMessages::importSourceRefused(), $this->failure('files_upload', ['path' => '/novo.pdf', 'file' => $file]), $url);
		}
		$this->assertSame([], $this->fetched);
		$this->assertArrayNotHasKey('/alice/files/novo.pdf', $this->tree->nodes);
	}

	/** A download that fails or answers a non-200 writes nothing and says so. */
	public function testAFailedDownloadWritesNothing(): void {
		$this->httpAnswers[self::URL] = new \RuntimeException('connection refused');
		$this->assertSame(CreationMessages::importFailed(), $this->failure('files_upload', ['path' => '/novo.pdf', 'file' => $this->file()]));
		$this->assertSame([self::URL], $this->fetched);
		$this->assertArrayNotHasKey('/alice/files/novo.pdf', $this->tree->nodes);
		$this->assertSame([], $this->tree->ops);
	}

	/** The download is bounded by the existing upload limit: declared in Content-Length and while streaming. */
	public function testTheDownloadIsBoundedByTheExistingUploadLimit(): void {
		$this->config->app['mcp'][CheckoutService::MAX_BYTES_KEY] = '100';
		$limit = 100;
		$this->httpAnswers[self::URL] = str_repeat('a', 101);
		$this->assertSame(CheckoutMessages::uploadTooLarge($limit), $this->failure('files_upload', ['path' => '/novo.pdf', 'file' => $this->file()]));
		$this->assertArrayNotHasKey('/alice/files/novo.pdf', $this->tree->nodes);
		$this->httpAnswers[self::URL] = str_repeat('a', 100);
		$out = $this->json('files_upload', ['path' => '/novo.pdf', 'file' => $this->file()]);
		$this->assertSame(100, $out['size']);
	}

	/** files_read with as_file returns the raw bytes as one embedded base64 resource plus metadata. */
	public function testFilesReadAsFileReturnsTheBytesInline(): void {
		$this->tree->addFile('/alice/files/Documentos/foto.bin', "\x00\x01\x02\xff", 'application/octet-stream');

		$result = $this->tool('files_read', ['path' => '/Documentos/foto.bin', 'as_file' => true]);

		$this->assertCount(2, $result['content']);
		$resource = $result['content'][0];
		$this->assertSame('resource', $resource['type']);
		$this->assertSame('mcp://files/Documentos/foto.bin', $resource['resource']['uri']);
		$this->assertSame('application/octet-stream', $resource['resource']['mimeType']);
		$this->assertSame(base64_encode("\x00\x01\x02\xff"), $resource['resource']['blob']);
		$this->assertSame('text', $result['content'][1]['type']);
		$meta = $result['structuredContent'];
		$this->assertSame('/Documentos/foto.bin', $meta['path']);
		$this->assertSame(4, $meta['size']);
		$this->assertSame('base64', $meta['encoding']);
		json_encode($result, JSON_THROW_ON_ERROR);
	}

	/** The inline bytes obey the existing read ceiling; no separate limit exists for as_file. */
	public function testFilesReadAsFileIsBoundedByTheExistingReadLimit(): void {
		$this->config->app['mcp'][FileReadLimit::MAX_BYTES_KEY] = '10';
		$this->tree->addFile('/alice/files/grande.bin', str_repeat('a', 11), 'application/octet-stream');
		$this->assertSame(TextExtractor::tooLarge(10), $this->failure('files_read', ['path' => '/grande.bin', 'as_file' => true]));
		$result = $this->tool('files_read', ['path' => '/Documentos/ata.md']);
		$this->assertSame('text', $result['content'][0]['type'], 'the plain text read is unaffected');
	}
}
