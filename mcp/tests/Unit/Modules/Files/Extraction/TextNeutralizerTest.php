<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * Document text never carries bidi overrides, isolates, directional marks, C0/C1 controls or DEL: only the tab and the
 * line feed the extractors emit survive. The same piece cleans ODS, ODT, DOCX and PDF text.
 */
final class TextNeutralizerTest extends TestCase {
	/** Every bidi control and every control character goes; tab, line feed and ordinary text stay. */
	public function testBidiAndControlsGoTabAndLineFeedStay(): void {
		$bidi = "\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}\u{2066}\u{2067}\u{2068}\u{2069}\u{200E}\u{200F}\u{061C}";
		self::assertSame("ab\tc\nd e", TextNeutralizer::clean("a{$bidi}b\tc\r\nd\x00\x07\x7F\u{0085}\u{009F} e"));
		self::assertSame("Olá \u{1F600} عربي", TextNeutralizer::clean("Olá \u{1F600} عربي"), 'letters of any script and emoji stay');
	}

	/** Carriage returns and form feeds become line feeds, so no line structure is lost. */
	public function testCarriageReturnsAndFormFeedsBecomeLineFeeds(): void {
		self::assertSame("a\nb\nc\nd", TextNeutralizer::clean("a\r\nb\rc\x0Cd"));
	}

	/** An ODT and a DOCX with a bidi override and DEL in their text read without them. */
	public function testOdtAndDocxTextIsNeutralized(): void {
		$odt = $this->zip('content.xml', '<?xml version="1.0"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
			. 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:p>' . "pago\u{202E}fdp.exe" . '&#127;</text:p></office:text></office:body></office:document-content>');
		$docx = $this->zip('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
			. "pago\u{2066}fdp\u{2069}.exe" . '</w:t></w:r></w:p></w:body></w:document>');
		self::assertSame('pagofdp.exe', $this->extractor()->extractBytes($odt, 'a.odt', 'application/vnd.oasis.opendocument.text', throwOnFailure: true));
		self::assertSame('pagofdp.exe', $this->extractor()->extractBytes($docx, 'a.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', throwOnFailure: true));
	}

	/** @param string $entry the body part @param string $xml its content @return string the archive bytes */
	private function zip(string $entry, string $xml): string {
		$path = tempnam(sys_get_temp_dir(), 'doc');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString($entry, $xml);
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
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
