<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Michael Heuer <michael@michael-heuer.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/** files_read and resources/read reach the spreadsheet reader through the shared extractor. */
final class TextExtractorOdsTest extends TestCase {
	private const MIME = 'application/vnd.oasis.opendocument.spreadsheet';

	private function extractor(): TextExtractor {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		return new TextExtractor($temp, new FileReadLimit((new InMemoryConfig())->mock($this)));
	}

	public function testAnOdsIsExtractedByMimeTypeOrExtension(): void {
		$this->assertTrue(TextExtractor::canExtract('plan.ods', ''));
		$this->assertTrue(TextExtractor::canExtract('plan', self::MIME));
		$this->assertTrue(TextExtractor::canExtract('PLAN.ODS', 'application/octet-stream'));
		$this->assertSame('text/plain', TextExtractor::textMime('plan.ods', self::MIME));
		$this->assertFalse(TextExtractor::canExtract('plan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
	}

	public function testTheCellsOfAnOdsAreReturnedAsText(): void {
		$xml = OdsTextTest::document('<table:table table:name="Saison"><table:table-row><table:table-cell><text:p>Deichbrand</text:p></table:table-cell>'
			. '<table:table-cell><text:p>Juli</text:p></table:table-cell></table:table-row></table:table>');
		$text = $this->extractor()->extractBytes(self::zip(['mimetype' => self::MIME, 'content.xml' => $xml]), 'plan.ods', self::MIME);
		$this->assertSame("## Saison\nDeichbrand\tJuli", $text);
	}

	/** A broken archive gets the same notice as a broken DOCX or ODT, or the parser error when the caller asks for it. */
	public function testACorruptOdsGetsTheExtractionNotice(): void {
		$this->assertSame(ReadingMessages::notExtracted('broken.ods'), $this->extractor()->extractBytes('not a zip', 'broken.ods', self::MIME));
		$this->assertSame(ReadingMessages::notExtracted('empty.ods'), $this->extractor()->extractBytes(self::zip(['mimetype' => self::MIME]), 'empty.ods', self::MIME));
		$this->expectException(\RuntimeException::class);
		$this->extractor()->extractBytes('not a zip', 'broken.ods', self::MIME, null, true);
	}

	/** The zip-bomb guard of DOCX and ODT holds for content.xml of a spreadsheet too. */
	public function testAnOversizedContentEntryIsRefused(): void {
		$bomb = self::zip(['content.xml' => str_repeat('A', FileReadLimit::ZIP_ENTRY_MAX_BYTES + 1)]);
		$this->assertSame(ReadingMessages::notExtracted('bomb.ods'), $this->extractor()->extractBytes($bomb, 'bomb.ods', self::MIME));
	}

	/**
	 * @param array<string, string> $entries archive entries
	 * @return string the archive bytes
	 */
	private static function zip(array $entries): string {
		$path = tempnam(sys_get_temp_dir(), 'mcpzip');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($entries as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}
}
