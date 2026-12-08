<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markup compatibility in ANY relationship part of a DOCX, XLSX or PPTX refuses the whole package before its text is
 * read, whether or not the reader would follow that part: the package root, the main document, a header, a notes slide,
 * a slide nothing points at. files_read, its versions and nc://files report it alike, transitional and Strict.
 */
final class PackageCompatibilityTest extends TestCase {
	private const MC = 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"';

	/** @return iterable<string,array{string,string}> the package kind and the relationship part that carries MCE */
	public static function places(): iterable {
		yield 'docx package root' => ['docx', '_rels/.rels'];
		yield 'docx main document' => ['docx', 'word/_rels/document.xml.rels'];
		yield 'docx header' => ['docx', 'word/_rels/header1.xml.rels'];
		yield 'xlsx package root' => ['xlsx', '_rels/.rels'];
		yield 'xlsx worksheet' => ['xlsx', 'xl/worksheets/_rels/sheet1.xml.rels'];
		yield 'pptx package root' => ['pptx', '_rels/.rels'];
		yield 'pptx notes slide' => ['pptx', 'ppt/notesSlides/_rels/notesSlide1.xml.rels'];
		yield 'pptx slide nothing points at' => ['pptx', 'ppt/slides/_rels/slide9.xml.rels'];
	}

	/** @param string $kind docx, xlsx or pptx @param string $part the relationship part with MCE */
	#[DataProvider('places')]
	public function testMarkupCompatibilityAnywhereRefusesThePackage(string $kind, string $part): void {
		foreach (['transitional' => false, 'Strict' => true] as $variant => $strict) {
			[$clean, $mime] = self::package($kind);
			$clean = $strict ? OoxmlFixture::strict($clean) : $clean;
			self::assertNotSame('', $this->tool($clean, 'a.' . $kind)['text'], $variant . ' ' . $kind . ': the clean package reads');
			$rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships" ' . self::MC
				. ' xmlns:x="urn:x" mc:Ignorable="x"><Relationship Id="rIdZ" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/z.png"/></Relationships>';
			if ($part === '_rels/.rels' || $part === 'word/_rels/document.xml.rels') {
				$rels = (string)preg_replace('/<Relationships ([^>]*)>/', '<Relationships $1 ' . self::MC . ' xmlns:x="urn:x" mc:Ignorable="x">', self::read($clean, $part), 1);
			}
			$bytes = OoxmlFixture::replace($clean, [$part => $rels]);
			$result = $this->tool($bytes, 'a.' . $kind);
			self::assertSame(['', 'extraction_failed', ReadingMessages::documentCompatibility()], [$result['text'], $result['lossless_reason'] ?? null, $result['notice'] ?? null], $variant . ' ' . $part);
			self::assertSame(ReadingMessages::documentCompatibility(), $this->extractor()->extractBytes($bytes, 'a.' . $kind, $mime), $variant . ' nc://files ' . $part);
		}
	}

	/** A DOCX has the same entry ceiling as the other Office packages: one entry more than the ceiling is refused whole. */
	public function testDocxEntriesHaveTheSameCeiling(): void {
		$parts = OoxmlFixture::docxParts();
		$extra = [];
		for ($i = count($parts); $i <= \OCA\Mcp\Modules\Files\Office\OfficeLimits::MAX_ENTRIES; $i++) {
			$extra['word/media/p' . $i . '.txt'] = 'x';
		}
		$bytes = OoxmlFixture::zip($parts + $extra);
		$result = $this->tool($bytes, 'many.docx');
		self::assertSame(['', 'document_too_large'], [$result['text'], $result['lossless_reason'] ?? null]);
		$within = OoxmlFixture::zip($parts + array_slice($extra, 1, null, true));
		self::assertSame('document_extraction', $this->tool($within, 'within.docx')['lossless_reason'] ?? null);
	}

	/** @param string $kind docx, xlsx or pptx @return array{0:string,1:string} a clean package with text, and its MIME type */
	private static function package(string $kind): array {
		return match ($kind) {
			'docx' => [OoxmlFixture::zip(OoxmlFixture::docxParts()), OoxmlFixture::DOCX],
			'xlsx' => [OoxmlFixture::xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>']), OoxmlFixture::XLSX],
			default => [OoxmlFixture::pptx([[OoxmlFixture::shape('', 'slide'), OoxmlFixture::shape('body', 'nota')]]), OoxmlFixture::PPTX],
		};
	}

	/** @param string $bytes a package @param string $name a part @return string that part */
	private static function read(string $bytes, string $name): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'pc');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$content = (string)$zip->getFromName($name);
		$zip->close();
		unlink($path);
		return $content;
	}

	/** @param string $bytes the file @param string $name its name @return array<string,mixed> what files_read builds */
	private function tool(string $bytes, string $name): array {
		return (new ToolTextContent($this->extractor()))->fromBytes($bytes, $name, '');
	}

	/** @return TextExtractor the extractor with the default ceilings */
	private function extractor(): TextExtractor {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		$memory = $this->createMock(MemoryLimit::class);
		$memory->method('value')->willReturn('-1');
		return new TextExtractor($temp, new FileReadLimit((new InMemoryConfig())->mock($this), $memory));
	}
}
