<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Tests\Unit\Support\HiddenText;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;
use OCA\Mcp\Tests\Unit\Tools\Mail\AttachmentSamples;

/** Reading and editing must never copy response metadata or notices into a file. */
final class FileReadContentTest extends FilesToolsTestCase {
	/** The complete file, including its BOM and line endings, survives repeated read/edit cycles. */
	public function testReadEditRoundTripKeepsEveryByte(): void {
		$original = "\u{FEFF}# ata\r\nOlá 😀\r\n{\"path\":\"user data\"}\n";
		$this->tree->addFile('/alice/files/Documentos/roundtrip.md', $original, 'text/markdown');
		for ($cycle = 0; $cycle < 2; $cycle++) {
			$result = $this->tool('files_read', ['path' => '/Documentos/roundtrip.md']);
			$text = implode('', array_column($result['content'], 'text'));
			$this->assertSame($original, $text);
			$this->assertSame([['type' => 'text', 'text' => $original]], $result['content']);
			$meta = $result['structuredContent'];
			$this->assertSame('/Documentos/roundtrip.md', $meta['path']);
			$this->assertSame(strlen($original), $meta['size']);
			$this->assertSame('text/markdown', $meta['mime']);
			$this->assertSame('personal', $meta['access']['scope']);
			$this->assertFalse($meta['truncated']);
			$this->assertTrue($meta['lossless']);
			$this->writeBack($text, $meta['etag']);
			$this->assertSame($original, $this->tree->nodes['/alice/files/Documentos/roundtrip.md']['content']);
		}
	}

	/** A cut stays on a UTF-8 boundary; the fixture recomposes its known tail to verify the write boundary. */
	public function testTruncatedReadContainsOnlyAnExactPrefix(): void {
		$prefix = str_repeat('a', TextExtractor::MAX_CHARS - 1) . '😀';
		$tail = "ç\r\nEND";
		$original = $prefix . $tail;
		$this->tree->addFile('/alice/files/Documentos/roundtrip.md', $original, 'text/markdown');
		$result = $this->tool('files_read', ['path' => '/Documentos/roundtrip.md']);
		$this->assertSame([['type' => 'text', 'text' => $prefix]], $result['content']);
		$meta = $result['structuredContent'];
		$this->assertTrue($meta['truncated']);
		$this->assertSame(TextExtractor::MAX_CHARS, $meta['returned_characters']);
		$this->assertSame(mb_strlen($original, 'UTF-8'), $meta['total_characters']);
		$this->assertSame(strlen($original), $meta['size']);
		$this->writeBack($result['content'][0]['text'] . $tail, $meta['etag']);
		$this->assertSame($original, $this->tree->nodes['/alice/files/Documentos/roundtrip.md']['content']);
	}

	/** Empty content is still a single text block; metadata never becomes the body. */
	public function testEmptyFileHasAnEmptyTextBlock(): void {
		$this->tree->addFile('/alice/files/empty.md', '', 'text/markdown');
		$result = $this->tool('files_read', ['path' => '/empty.md']);
		$this->assertSame([['type' => 'text', 'text' => '']], $result['content']);
		$this->assertFalse($result['structuredContent']['truncated']);
	}

	/** Invalid UTF-8 remains readable but explicitly cannot be round-tripped through text. */
	public function testInvalidUtf8IsReadableWithALosslessWarning(): void {
		$this->tree->addFile('/alice/files/latin.csv', "Jo\xE3o;Rio\r\n", 'text/csv');
		$result = $this->tool('files_read', ['path' => '/latin.csv']);
		$this->assertSame([['type' => 'text', 'text' => mb_scrub("Jo\xE3o;Rio\r\n", 'UTF-8')]], $result['content']);
		$this->assertFalse($result['structuredContent']['lossless']);
		$this->assertSame('invalid_utf8', $result['structuredContent']['lossless_reason']);
	}

	public function testMarkedReadKeepsReusablePathAndExactReplacement(): void {
		$path = "/Documentos/hidden\u{200B}.md";
		$stored = "/alice/files" . $path;
		$original = "\u{FEFF}می\u{200C}روم 👩\u{200D}💻 soft\u{00AD}hyphen\nA\u{200B}\u{E0041}B\u{202E}C\u{2028}\tD\r\n";
		$this->tree->addFile($stored, $original, 'text/markdown');
		$read = $this->tool('files_read', ['path' => $path]);
		$data = $read['structuredContent'];
		self::assertSame($path, $data['path']);
		self::assertSame('/Documentos/hidden�.md', $data['displayPath']);
		self::assertSame("\u{FEFF}می\u{200C}روم 👩\u{200D}💻 soft\u{00AD}hyphen\nA�B�C�\tD\r\n", $data['text']);
		self::assertSame($data['text'], $read['content'][0]['text']);
		self::assertFalse($data['lossless']);
		self::assertSame('hidden_characters', $data['lossless_reason']);
		self::assertStringContainsString('without the marker', $data['literalness_notice']);
		$args = ['path' => $data['path'], 'etag' => $data['etag'], 'new' => 'E'];
		try {
			$this->plan('files_replace', $args + ['old' => 'A�B']);
			self::fail('A copied marker was matched as a wildcard');
		} catch (\OCA\Mcp\Mcp\Tools\Results\ToolFailure $error) {
			self::assertStringContainsString('did not match exactly', $error->getMessage());
		}
		self::assertSame($original, $this->tree->nodes[$stored]['content']);
		$this->json('files_replace', $args + ['old' => 'D', 'confirm' => true]);
		self::assertSame(str_replace('D', 'E', $original), $this->tree->nodes[$stored]['content']);
	}

	public function testMultilineSnippetCopiedFromTheReadMatchesWindowsLineEndings(): void {
		$this->tree->addFile('/alice/files/newlines.txt', "one\r\ntwo\rthree\n", 'text/plain');
		$data = $this->tool('files_read', ['path' => '/newlines.txt'])['structuredContent'];
		self::assertSame("one\r\ntwo\rthree\n", $data['text']);
		self::assertTrue($data['lossless']);
		self::assertArrayNotHasKey('literalness_notice', $data);
		$this->json('files_replace', ['path' => $data['path'], 'etag' => $data['etag'], 'old' => substr($data['text'], 0, 8), 'new' => 'updated', 'confirm' => true]);
		self::assertSame("updated\rthree\n", $this->tree->nodes['/alice/files/newlines.txt']['content']);
	}

	/** Document extraction identifies its source and method without mixing notices into extracted text. */
	public function testDocumentTextAndFailuresKeepMetadataOutsideTheBody(): void {
		$this->tree->addFile('/alice/files/sample.pdf', \OCA\Mcp\Tests\Unit\Tools\BrokenTextSamples::pdf(), 'application/pdf');
		$result = $this->tool('files_read', ['path' => '/sample.pdf']);
		$this->assertSame([['type' => 'text', 'text' => \OCA\Mcp\Tests\Unit\Tools\BrokenTextSamples::PDF_TEXT]], $result['content']);
		$this->assertSame('pdf', $result['structuredContent']['extraction_method']);
		$this->assertSame('/sample.pdf', $result['structuredContent']['path']);
		$this->assertFalse($result['structuredContent']['lossless']);
		$this->tree->addFile('/alice/files/broken.pdf', 'not a PDF', 'application/pdf');
		$result = $this->tool('files_read', ['path' => '/broken.pdf']);
		$this->assertSame([['type' => 'text', 'text' => '']], $result['content']);
		$this->assertSame('extraction_failed', $result['structuredContent']['lossless_reason']);
		$this->assertArrayHasKey('notice', $result['structuredContent']);
	}

	public function testOfficeReadsMarkHiddenTagsInTheToolOutput(): void {
		$text = 'Report' . HiddenText::controls();
		$files = [
			['report.odt', 'application/vnd.oasis.opendocument.text', AttachmentSamples::odt($text), 'Report�'],
			['report.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', AttachmentSamples::docx($text, 'End'), "Report�\nEnd"],
		];
		foreach ($files as [$name, $mime, $bytes, $shown]) {
			$this->tree->addFile('/alice/files/' . $name, $bytes, $mime);
			$result = $this->tool('files_read', ['path' => '/' . $name]);
			self::assertSame($shown, $result['content'][0]['text']);
			self::assertSame($shown, $result['structuredContent']['text']);
		}
	}

	/** @return iterable<string,array{string}> normal, BOM, truncated and repaired text */
	public static function structuredBodies(): iterable {
		yield 'normal' => ["# Plain\r\n"];
		yield 'bom' => ["\u{FEFF}# BOM\r\n😀"];
		yield 'truncated' => [str_repeat('a', TextExtractor::MAX_CHARS - 1) . '😀tail'];
		yield 'invalid' => ["Jo\xE3o"];
	}

	/** @param string $bytes stored body @return void */
	#[\PHPUnit\Framework\Attributes\DataProvider('structuredBodies')]
	public function testStructuredTextIsIdenticalToTheOnlyTextBlock(string $bytes): void {
		$this->tree->addFile('/alice/files/body.txt', $bytes, 'text/plain');
		$result = $this->tool('files_read', ['path' => '/body.txt']);
		$this->assertCount(1, $result['content']);
		$this->assertArrayHasKey('text', $result['structuredContent']);
		$this->assertSame($result['content'][0]['text'], $result['structuredContent']['text']);
	}

	/** A no-op snippet replacement must not manufacture a BOM delta in either preview or receipt. */
	public function testIdenticalSnippetReplacementHasNoBomDiff(): void {
		$this->tree->addFile('/alice/files/bom.md', "\u{FEFF}# ata\r\n", 'text/markdown');
		$args = ['path' => '/bom.md', 'old' => 'ata', 'new' => 'ata'];
		$this->assertSame('', $this->plan('files_replace', $args)['diff']);
		$this->assertSame('', $this->json('files_replace', $args + ['confirm' => true])['diff']);
	}

	/** @param string $content complete content @param string $etag read revision @return void */
	private function writeBack(string $content, string $etag): void {
		$args = ['path' => '/Documentos/roundtrip.md', 'content' => $content, 'etag' => $etag];
		$before = $this->tree->nodes['/alice/files/Documentos/roundtrip.md']['content'];
		$plan = $this->plan('files_edit', $args);
		$this->assertSame('files_edit', $plan['action']);
		$this->assertSame('', $plan['diff'], 'an identical read/write must not show a BOM change');
		$this->assertSame($before, $this->tree->nodes['/alice/files/Documentos/roundtrip.md']['content']);
		$done = $this->json('files_edit', $args + ['confirm' => true]);
		$this->assertSame('', $done['diff']);
	}
}
