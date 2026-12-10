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
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Macro-enabled DOCM, XLSM and PPTM read as text like DOCX, XLSX and PPTX, by extension or by their native MIME type,
 * in files_read and nc://files. Only the text is read: the VBA project is never run nor extracted.
 */
final class MacroFormatsTest extends TestCase {
	private const VBA = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . 'Attribute VB_Name = "Module1"' . "\nSub Auto_Open()\nEnd Sub";

	/** @return iterable<string,array{string,string,string,string}> extension, MIME type, method and the text it reads */
	public static function formats(): iterable {
		yield 'docm' => ['docm', 'application/vnd.ms-word.document.macroEnabled.12', 'docx', 'Olá'];
		yield 'xlsm' => ['xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12', 'xlsx', "## S\ncélula"];
		yield 'pptm' => ['pptm', 'application/vnd.ms-powerpoint.presentation.macroEnabled.12', 'pptx', "## Slide 1\nslide"];
	}

	/** @param string $extension the file extension @param string $mime its MIME type @param string $method extraction method @param string $text expected text */
	#[DataProvider('formats')]
	public function testMacroEnabledFormatsRead(string $extension, string $mime, string $method, string $text): void {
		$bytes = self::package($extension);
		$extractor = $this->extractor();
		foreach (['by extension' => ['a.' . $extension, ''], 'by MIME type' => ['a', $mime], 'by MIME type in capitals' => ['a', strtoupper($mime)]] as $how => [$name, $type]) {
			self::assertTrue(TextExtractor::canExtract($name, $type), $how);
			self::assertSame('text/plain', TextExtractor::textMime($name, $type), $how);
			$result = (new ToolTextContent($extractor))->fromBytes($bytes, $name, $type);
			self::assertSame([$method, 'document_extraction'], [$result['extraction_method'], $result['lossless_reason'] ?? null], $how);
			self::assertStringContainsString($text, $result['text'], $how);
			self::assertStringNotContainsString('Auto_Open', $result['text'], $how . ': the macros are not read');
			self::assertStringContainsString($text, $extractor->extractBytes($bytes, $name, $type), $how . ' (nc://files)');
		}
	}

	/** A real macro-enabled workbook from the Open XML SDK test assets reads its sheets; its VBA project stays unread. */
	public function testOpenXmlSdkMacroWorkbookReads(): void {
		$bytes = (string)file_get_contents(dirname(__DIR__, 4) . '/fixtures/office/macro.xlsm');
		foreach (['macro.xlsm' => '', 'macro' => 'application/vnd.ms-excel.sheet.macroEnabled.12'] as $name => $mime) {
			$result = (new ToolTextContent($this->extractor()))->fromBytes($bytes, $name, $mime);
			self::assertSame("## Sheet1\n1\n2\n3\n6\n\n## Sheet2\n\n## Sheet3", $result['text'], $name);
			self::assertSame(['xlsx', 'document_extraction', 'A1:A4'], [$result['extraction_method'], $result['lossless_reason'] ?? null, $result['sheets'][0]['range'] ?? null], $name);
		}
	}

	/** @param string $extension docm, xlsm or pptm @return string a macro-enabled package with its VBA project */
	private static function package(string $extension): string {
		$vba = ['application/vnd.ms-office.vbaProject'];
		return match ($extension) {
			'docm' => OoxmlFixture::zip(OoxmlFixture::docxParts(extra: ['word/vbaProject.bin' => self::VBA])),
			'xlsm' => OoxmlFixture::replace(OoxmlFixture::xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>célula</t></is></c></row>']),
				['xl/vbaProject.bin' => self::VBA, '[Content_Types].xml' => OoxmlFixture::types(['xl/workbook.xml' => 'application/vnd.ms-excel.sheet.macroEnabled.main+xml',
					'xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
					'xl/sharedStrings.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml'], '<Default Extension="bin" ContentType="' . $vba[0] . '"/>')]),
			default => OoxmlFixture::replace(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'slide'), null]]),
				['ppt/vbaProject.bin' => self::VBA, '[Content_Types].xml' => OoxmlFixture::types(['ppt/presentation.xml' => 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml',
					'ppt/slides/slide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml'], '<Default Extension="bin" ContentType="' . $vba[0] . '"/>')]),
		};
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
