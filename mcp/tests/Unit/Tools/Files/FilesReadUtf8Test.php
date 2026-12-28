<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Tests\Unit\Tools\BrokenTextSamples;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Issue #25: files_read (and files_version_read and resources/read, which share {@see TextExtractor::extractBytes()})
 * return valid UTF-8 for documents whose parser output is not, so the response encodes without a substitution flag
 * and keeps the characters that can be read back.
 */
final class FilesReadUtf8Test extends FilesToolsTestCase {
	private const REVISION_CHANGED = 'The file changed. Start again from the first page (offset 0).';

	/**
	 * A PDF whose ToUnicode map holds a surrogate pair reads with the character, through files_read.
	 *
	 * @return void
	 */
	public function testPdfWithASurrogatePairReadsThroughFilesRead(): void {
		$this->tree->addFile('/alice/files/Documentos/emoji.pdf', BrokenTextSamples::pdf(), 'application/pdf');
		$result = $this->tool('files_read', ['path' => '/Documentos/emoji.pdf']);
		$this->assertSame(BrokenTextSamples::PDF_TEXT, $result['content'][0]['text']);
		json_encode($result, JSON_THROW_ON_ERROR);
	}

	/**
	 * A PDF given as bytes (a stored version) comes back as valid UTF-8 with its characters.
	 *
	 * @return void
	 */
	public function testPdfBytesComeBackAsValidUtf8(): void {
		$extractor = new TextExtractor($this->temp, new FileReadLimit($this->config->mock($this)));
		$this->assertSame(BrokenTextSamples::PDF_TEXT, $extractor->extractBytes(BrokenTextSamples::pdf(), 'v.pdf', 'application/pdf'));
	}

	/**
	 * DOCX and ODT whose XML declares Windows-1252 and holds entities come back as valid UTF-8 with every letter.
	 *
	 * @return void
	 */
	#[RequiresPhpExtension('zip')]
	public function testSingleByteDocumentsComeBackAsValidUtf8(): void {
		$extractor = new TextExtractor($this->temp, new FileReadLimit($this->config->mock($this)));
		$latin = BrokenTextSamples::LATIN_TEXT;
		$this->assertSame($latin . "\n" . $latin, $extractor->extractBytes(BrokenTextSamples::docx(), 'v.docx', ''));
		$this->assertSame($latin, $extractor->extractBytes(BrokenTextSamples::odt(), 'v.odt', ''));
	}

	/** @return void */
	public function testPlainTextPaginationPreservesUnicodeAndContinuation(): void {
		$path = '/Documentos/paged.txt';
		$body = 'á🙂漢字' . str_repeat('x', 100005);
		$this->tree->addFile('/alice/files' . $path, $body, 'text/plain');
		$legacy = $this->tool('files_read', ['path' => $path]);
		$this->assertTrue($legacy['structuredContent']['truncated']);
		$this->assertArrayNotHasKey('next_offset', $legacy['structuredContent']);
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 3]);
		$meta = $first['structuredContent'];
		$this->assertSame('á🙂漢', $first['content'][0]['text']);
		$this->assertSame(3, $meta['next_offset']);
		$this->assertSame(100009, $meta['total_characters']);
		$this->assertTrue($meta['has_more']);
		$second = $this->tool('files_read', ['path' => $path, 'offset' => $meta['next_offset'], 'limit' => 100000, 'expected_etag' => $meta['etag']]);
		$last = $this->tool('files_read', ['path' => $path, 'offset' => $second['structuredContent']['next_offset'], 'expected_etag' => $meta['etag']]);
		$this->assertSame($body, $first['content'][0]['text'] . $second['content'][0]['text'] . $last['content'][0]['text']);
		$this->assertFalse($last['structuredContent']['has_more']);
		$this->assertTrue($last['structuredContent']['truncated']);
		$this->assertNull($last['structuredContent']['next_offset']);
	}

	/** @return void */
	public function testOneMebibyteReadReassemblesTheSourceAcrossMultibytePageBoundaries(): void {
		$path = '/Documentos/large.txt';
		$limit = 25000;
		$segment = '漢' . str_repeat('x', $limit - 2) . '🙂';
		$body = str_pad(str_repeat($segment, 32), 1024 ** 2, 'z');
		$this->assertSame(1024 ** 2, strlen($body));
		$this->tree->addFile('/alice/files' . $path, $body);

		$args = ['path' => $path, 'limit' => $limit];
		$assembled = '';
		$offset = 0;
		for ($page = 0; $page < 42; $page++) {
			$result = $this->tool('files_read', $args);
			$text = $result['content'][0]['text'];
			$meta = $result['structuredContent'];
			$this->assertTrue(mb_check_encoding($text, 'UTF-8'));
			$this->assertTrue($meta['lossless']);
			$this->assertSame($offset, $meta['offset']);
			if ($page < 32) {
				$this->assertSame($segment, $text);
			}
			$assembled .= $text;
			$offset += mb_strlen($text, 'UTF-8');
			if (!$meta['has_more']) {
				$this->assertNull($meta['next_offset']);
				break;
			}
			$this->assertSame($offset, $meta['next_offset']);
			$args['offset'] = $meta['next_offset'];
			$args['expected_etag'] = $meta['etag'];
		}
		$this->assertFalse($meta['has_more']);
		$this->assertSame($body, $assembled);
	}

	/** @return void */
	public function testContinuationRejectsMissingOrMismatchedEtag(): void {
		$path = '/Documentos/ata.md';
		$this->assertSame('A continuation requires expected_etag from the preceding page.', $this->failure('files_read', ['path' => $path, 'offset' => 1]));
		$this->assertSame(self::REVISION_CHANGED, $this->failure('files_read', ['path' => $path, 'offset' => 1, 'expected_etag' => 'stale-revision']));
	}

	/** @return void */
	public function testPaginationRefusesAnOffsetPastEnd(): void {
		$path = '/Documentos/ata.md';
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
		$this->assertSame('Invalid text page range.', $this->failure('files_read', ['path' => $path, 'offset' => 100, 'expected_etag' => $first['structuredContent']['etag']]));
	}

	/** @return void */
	public function testPaginationRejectsActuallyChangedRevision(): void {
		$path = '/Documentos/ata.md';
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
		$this->tree->node('/alice/files' . $path)->putContent('new content');
		$this->assertSame(self::REVISION_CHANGED, $this->failure('files_read', ['path' => $path, 'offset' => 1, 'expected_etag' => $first['structuredContent']['etag']]));
	}

	/** @return void */
	public function testPaginationRejectsRevisionChangedWhileReadingAnEqualSizeFile(): void {
		$path = '/Documentos/changing.txt';
		$this->tree->addFile('/alice/files' . $path, 'old');
		$this->tree->afterOpen = fn (string $openedPath) => $this->tree->node($openedPath)->putContent('new');
		$this->assertSame(self::REVISION_CHANGED, $this->failure('files_read', ['path' => $path, 'limit' => 1]));
		$this->assertSame(['/alice/files' . $path], $this->tree->opened);
	}

	/** @return void */
	public function testStableSizeMismatchSuggestsAnUnpagedReadOrCheckout(): void {
		$path = '/Documentos/size-mismatch.txt';
		$this->tree->addFile('/alice/files' . $path, 'text', 'text/plain', ['size' => 6]);
		$this->assertSame('The file size could not be verified. Try files_read without pagination or use files_checkout.',
			$this->failure('files_read', ['path' => $path, 'limit' => 1]));
		$this->assertSame('text', $this->tool('files_read', ['path' => $path])['content'][0]['text']);
	}

	/** @return void */
	public function testSmallPagesCannotBypassTheConfiguredByteLimit(): void {
		$path = '/Documentos/large.txt';
		$stored = '/alice/files' . $path;
		$this->config->app['mcp'][\OCA\Mcp\Modules\Files\Extraction\FileReadLimit::MAX_BYTES_KEY] = '8';
		$this->tree->addFile($stored, '🙂🙂x');
		$message = \OCA\Mcp\Modules\Files\Extraction\TextExtractor::tooLarge(8);
		$this->assertSame($message, $this->failure('files_read', ['path' => $path, 'limit' => 1]));
		$this->assertSame([], $this->tree->opened);

		$this->tree->nodes[$stored]['size'] = 8;
		$this->assertSame($message, $this->failure('files_read', ['path' => $path, 'limit' => 1]));
		$this->assertSame([$stored], $this->tree->opened);
	}

	/** @return void */
	public function testPaginationRefusesInvalidUtf8AndDocumentExtraction(): void {
		$path = '/Documentos/broken.json';
		$this->tree->addFile('/alice/files' . $path, "\xFF", 'application/json');
		$this->assertSame('Pagination is supported only for valid UTF-8 plain text files.', $this->failure('files_read', ['path' => $path, 'limit' => 1]));
		$this->tree->addFile('/alice/files/Documentos/emoji.pdf', BrokenTextSamples::pdf(), 'application/pdf');
		$this->assertSame('Pagination is supported only for valid UTF-8 plain text files.', $this->failure('files_read', ['path' => '/Documentos/emoji.pdf', 'limit' => 1]));
	}

	/** @return void */
	public function testContinuationMarksInternalBomAndKeepsSourceOffset(): void {
		$path = '/Documentos/controls.txt';
		$this->tree->addFile('/alice/files' . $path, "a\u{FEFF}\u{202E}b", 'text/plain');
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
		$next = $this->tool('files_read', ['path' => $path, 'offset' => 1, 'limit' => 2, 'expected_etag' => $first['structuredContent']['etag']]);
		$this->assertSame("\u{FFFD}", $next['content'][0]['text']);
		$this->assertFalse($next['structuredContent']['lossless']);
		$this->assertSame(1, $next['structuredContent']['returned_characters']);
		$this->assertSame(3, $next['structuredContent']['next_offset']);
		$last = $this->tool('files_read', ['path' => $path, 'offset' => 3, 'expected_etag' => $first['structuredContent']['etag']]);
		$this->assertSame('b', $last['content'][0]['text']);
	}

	/** @return void */
	public function testContinuationPreservesVariationSelectorsAndJoiners(): void {
		$path = '/Documentos/emoji.txt';
		foreach (["⚠\u{FE0F}", "1\u{FE0F}\u{20E3}", "👩\u{200D}💻"] as $body) {
			$this->tree->addFile('/alice/files' . $path, $body);
			$first = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
			$meta = $first['structuredContent'];
			$last = $this->tool('files_read', ['path' => $path, 'offset' => $meta['next_offset'], 'expected_etag' => $meta['etag']]);
			$this->assertSame($body, $first['content'][0]['text'] . $last['content'][0]['text']);
			$this->assertTrue($meta['lossless']);
			$this->assertTrue($last['structuredContent']['lossless']);
		}
	}

	/** @return void */
	public function testEmptyFileAndExactEndHaveNoContinuation(): void {
		$path = '/Documentos/empty.json';
		$this->tree->addFile('/alice/files' . $path, '', 'application/json');
		$empty = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
		$this->assertSame('', $empty['content'][0]['text']);
		$this->assertFalse($empty['structuredContent']['truncated']);
		$this->assertFalse($empty['structuredContent']['has_more']);
		$this->assertNull($empty['structuredContent']['next_offset']);
		$path = '/Documentos/ata.md';
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 1]);
		$end = $this->tool('files_read', ['path' => $path, 'offset' => $first['structuredContent']['total_characters'], 'expected_etag' => $first['structuredContent']['etag']]);
		$this->assertSame('', $end['content'][0]['text']);
		$this->assertFalse($end['structuredContent']['has_more']);
		$this->assertTrue($end['structuredContent']['truncated']);
	}

	/** @return void */
	public function testJsonPaginationPreservesBytes(): void {
		$path = '/Documentos/sync-data.json';
		$body = 'pf_2__' . json_encode(['tasks' => ['title' => 'Übung 🙂', 'notes' => str_repeat('x', 100005)]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$this->tree->addFile('/alice/files' . $path, $body, 'application/json');
		$first = $this->tool('files_read', ['path' => $path, 'limit' => 100000]);
		$last = $this->tool('files_read', ['path' => $path, 'offset' => $first['structuredContent']['next_offset'], 'expected_etag' => $first['structuredContent']['etag']]);
		$this->assertSame($body, $first['content'][0]['text'] . $last['content'][0]['text']);
		$this->assertTrue($first['structuredContent']['lossless']);
		$this->assertTrue($last['structuredContent']['lossless']);
	}

	/** Shared text is refused before extraction, with or without pagination. */
	public function testReadRespectsTheDownloadAttribute(): void {
		$path = '/Documentos/shared.txt';
		$absolute = '/alice/files' . $path;
		$this->tree->addFile($absolute, 'shared text', 'text/plain', ['scope' => 'shared', 'download' => false]);

		foreach ([[], ['limit' => 64]] as $args) {
			self::assertSame('Downloading the contents of this file is not allowed.', $this->failure('files_read', ['path' => $path] + $args));
		}
		self::assertNotContains($absolute, $this->tree->opened);

		$this->tree->nodes[$absolute]['download'] = true;
		foreach ([[], ['limit' => 64]] as $args) {
			self::assertSame('shared text', $this->tool('files_read', ['path' => $path] + $args)['content'][0]['text']);
		}
	}

}
