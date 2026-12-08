<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * ODS, ODT and DOCX read in files_read refuse a part flooded with processing instructions, comments or CDATA on its
 * bytes, before any parser: libxml keeps those nodes until their parent closes, outside PHP's memory limit, and the
 * tag-stripping reader of ODT and DOCX copies the whole part several times. The ceiling is the one of the Office
 * packages ({@see OfficeLimits::MAX_MARKUP}); each flood runs in a process of its own, with a memory limit of 64 MB,
 * and the resident memory of that process (RSS) is measured around the read.
 */
final class MarkupFloodTest extends TestCase {
	private const ODS = 'application/vnd.oasis.opendocument.spreadsheet';
	private const ODT = 'application/vnd.oasis.opendocument.text';
	private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

	/** @return iterable<string,array{string,string}> format and kind of flood */
	public static function floods(): iterable {
		foreach (['ods', 'odt', 'docx'] as $format) {
			yield $format . ' with processing instructions' => [$format, 'pi'];
			yield $format . ' with comments' => [$format, 'comment'];
		}
	}

	/** @param string $format ods, odt or docx @param string $kind pi or comment */
	#[DataProvider('floods')]
	#[RunInSeparateProcess]
	public function testFloodIsRefusedWholeWithinLowMemory(string $format, string $kind): void {
		ini_set('memory_limit', '64M');
		$markup = '';
		for ($i = 0; $i < 700000; $i++) {
			$markup .= $kind === 'pi' ? '<?p' . bin2hex(random_bytes(4)) . '?>' : '<!--' . bin2hex(random_bytes(4)) . '-->';
		}
		$bytes = self::document($format, $markup);
		unset($markup);
		$before = self::rss();
		$result = (new ToolTextContent(self::extractor($this)))->fromBytes($bytes, 'flood.' . $format, '');
		$growth = intdiv(max(0, self::rss() - $before), 1048576);
		self::assertSame(['', 'document_too_large', ReadingMessages::documentTooLarge()], [$result['text'], $result['lossless_reason'] ?? null, $result['notice'] ?? null]);
		self::assertLessThan(16, $growth, 'RSS growth in MiB');
	}

	/** Up to the ceiling the document reads as before; the XML declaration counts too. */
	public function testWithinTheCeilingTheTextIsRead(): void {
		$within = str_repeat('<!--c-->', OfficeLimits::MAX_MARKUP - 1);
		foreach (['ods' => self::ODS, 'odt' => self::ODT, 'docx' => self::DOCX] as $format => $mime) {
			self::assertStringContainsString('Olá', self::extractor($this)->extractBytes(self::document($format, $within), 'a.' . $format, $mime, throwOnFailure: true), $format);
			$over = self::document($format, $within . '<?p?>');
			self::assertSame(ReadingMessages::documentTooLarge(), self::extractor($this)->extractBytes($over, 'a.' . $format, $mime), $format);
		}
	}

	/** ODT and DOCX now pass the same byte checks as every other document part: a DTD is refused, never stripped. */
	public function testOdtAndDocxWithADtdAreRefused(): void {
		foreach (['odt', 'docx'] as $format) {
			$bytes = self::document($format, '', '<!DOCTYPE d [<!ENTITY e "x">]>');
			$result = (new ToolTextContent(self::extractor($this)))->fromBytes($bytes, 'a.' . $format, '');
			self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $format);
		}
	}

	/**
	 * @param string $format ods, odt or docx
	 * @param string $markup what goes inside the first paragraph
	 * @param string $prolog what goes between the XML declaration and the root
	 * @return string the document
	 */
	private static function document(string $format, string $markup, string $prolog = ''): string {
		[$entry, $xml] = match ($format) {
			'ods' => ['content.xml', '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
				. 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">'
				. '<office:body><office:spreadsheet><table:table table:name="S"><table:table-row><table:table-cell><text:p>' . $markup
				. 'Olá</text:p></table:table-cell></table:table-row></table:table></office:spreadsheet></office:body></office:document-content>'],
			'odt' => ['content.xml', '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
				. 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:p>' . $markup
				. 'Olá</text:p></office:text></office:body></office:document-content>'],
			default => ['word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>'
				. $markup . '<w:r><w:t>Olá</w:t></w:r></w:p></w:body></w:document>'],
		};
		$path = (string)tempnam(sys_get_temp_dir(), 'flood');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString($entry, '<?xml version="1.0" encoding="UTF-8"?>' . $prolog . $xml);
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}

	/** @return int the peak resident memory of this process, in bytes */
	private static function rss(): int {
		return (int)getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
	}

	/** @param TestCase $test the running test @return TextExtractor the extractor with the default ceilings */
	private static function extractor(TestCase $test): TextExtractor {
		$temp = $test->getMockBuilder(ITempManager::class)->getMock();
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		$memory = $test->getMockBuilder(MemoryLimit::class)->disableOriginalConstructor()->getMock();
		$memory->method('value')->willReturn('-1');
		return new TextExtractor($temp, new FileReadLimit((new InMemoryConfig())->mock($test), $memory));
	}
}
