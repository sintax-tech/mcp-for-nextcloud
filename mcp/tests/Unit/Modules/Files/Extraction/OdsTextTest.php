<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\OdsText;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * #72: OpenDocument spreadsheets read as text, from real .ods archives built here with ZipArchive: sheets, rows and
 * tab-separated cells, merged cells, repetitions collapsed without expansion, displayed values of numbers and dates,
 * breaks inside a cell, and the ceiling that refuses the whole text.
 */
final class OdsTextTest extends TestCase {
	private const NS = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
		. 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"';

	/** Several sheets, one section each, one line per row, cells separated by tabs. */
	public function testSheetsRowsAndCells(): void {
		$text = $this->read($this->sheet('Plano', $this->row('Item', 'Qtd') . $this->row('Café', 'Dois'))
			. $this->sheet('Resumo', $this->row('Total')));
		self::assertSame("## Plano\nItem\tQtd\nCafé\tDois\n\n## Resumo\nTotal", $text);
	}

	/** Numbers and dates read as Calc displays them (text:p), not as their stored value. */
	public function testDisplayedValuesOfNumbersAndDates(): void {
		$cells = '<table:table-cell office:value-type="float" office:value="1234.5"><text:p>1.234,50</text:p></table:table-cell>'
			. '<table:table-cell office:value-type="date" office:date-value="2026-12-08"><text:p>08/12/2026</text:p></table:table-cell>';
		self::assertSame("## S\n1.234,50\t08/12/2026", $this->read($this->sheet('S', '<table:table-row>' . $cells . '</table:table-row>')));
	}

	/** A merged area keeps its columns: a covered cell is an empty cell between tabs. */
	public function testCoveredCellsKeepTheirColumns(): void {
		$row = '<table:table-row><table:table-cell table:number-columns-spanned="2"><text:p>Mesclado</text:p></table:table-cell>'
			. '<table:covered-table-cell/><table:table-cell><text:p>Depois</text:p></table:table-cell></table:table-row>';
		self::assertSame("## S\nMesclado\t\tDepois", $this->read($this->sheet('S', $row)));
	}

	/** Huge empty repetitions collapse: trailing ones vanish, empty runs before content cost only what is written. */
	public function testRepetitionsCollapseWithoutExpansion(): void {
		$row = '<table:table-row><table:table-cell><text:p>A</text:p></table:table-cell>'
			. '<table:table-cell table:number-columns-repeated="2"/><table:table-cell><text:p>D</text:p></table:table-cell>'
			. '<table:table-cell table:number-columns-repeated="16380"/></table:table-row>';
		$sheet = $this->sheet('S', $row . '<table:table-row table:number-rows-repeated="2"><table:table-cell table:number-columns-repeated="1024"/></table:table-row>'
			. $this->row('Fim') . '<table:table-row table:number-rows-repeated="1048570"><table:table-cell table:number-columns-repeated="1024"/></table:table-row>');
		$before = memory_get_peak_usage();
		self::assertSame("## S\nA\t\t\tD\n\n\nFim", $this->read($sheet));
		self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before, 'the repetitions were not expanded');
	}

	/** A repeated cell or row with content is written as often as it repeats. */
	public function testRepeatedContentIsWritten(): void {
		$row = '<table:table-row table:number-rows-repeated="2"><table:table-cell table:number-columns-repeated="3"><text:p>x</text:p></table:table-cell></table:table-row>';
		self::assertSame("## S\nx\tx\tx\nx\tx\tx", $this->read($this->sheet('S', $row)));
	}

	/** Paragraphs and line breaks inside a cell become " / ", a tab inside it a space: the row never breaks. */
	public function testBreaksInsideACellStayOnTheRow(): void {
		$cell = '<table:table-cell><text:p>Linha 1<text:line-break/>Linha 2</text:p><text:p>Par<text:tab/>2<text:s text:c="2"/>fim</text:p></table:table-cell>';
		self::assertSame("## S\nLinha 1 / Linha 2 / Par 2  fim\tB",
			$this->read($this->sheet('S', '<table:table-row>' . $cell . '<table:table-cell><text:p>B</text:p></table:table-cell></table:table-row>')));
	}

	/** A comment on a cell is not what the cell shows. */
	public function testCellCommentsAreLeftOut(): void {
		$cell = '<table:table-cell><office:annotation><text:p>comentário</text:p></office:annotation><text:p>valor</text:p></table:table-cell>';
		self::assertSame("## S\nvalor", $this->read($this->sheet('S', '<table:table-row>' . $cell . '</table:table-row>')));
	}

	/** Past the ceiling of expanded cells the whole text is refused with the reason, never cut. */
	public function testCeilingRefusesTheWholeText(): void {
		$row = '<table:table-row table:number-rows-repeated="' . (OdsText::MAX_CELLS + 1) . '"><table:table-cell><text:p>x</text:p></table:table-cell></table:table-row>';
		$result = (new ToolTextContent($this->extractor()))->fromBytes($this->ods($this->sheet('S', $this->row('cabeçalho') . $row)), 'grande.ods', TextExtractor::ODS);
		self::assertSame(['text' => '', 'extraction_method' => 'ods', 'lossless' => false, 'lossless_reason' => 'spreadsheet_too_large',
			'notice' => ReadingMessages::spreadsheetTooLarge()], $result);
		self::assertSame(ReadingMessages::spreadsheetTooLarge(),
			$this->extractor()->extractBytes($this->ods($this->sheet('S', $row)), 'grande.ods', TextExtractor::ODS));
	}

	/** The byte refusal has the same truthful notice and empty text as the cell refusal. */
	public function testByteLimitRefusalNotice(): void {
		$ods = $this->ods($this->sheet('S', $this->row(str_repeat('x', OdsText::MAX_BYTES - 4))));
		$result = (new ToolTextContent($this->extractor()))->fromBytes($ods, 'large.ods', TextExtractor::ODS);
		self::assertSame([
			'text' => '', 'extraction_method' => 'ods', 'lossless' => false,
			'lossless_reason' => 'spreadsheet_too_large', 'notice' => 'The spreadsheet is too large to extract as text.',
		], $result);
	}

	/** @return iterable<string,array{string}> a large text repeated across columns or rows */
	public static function largeRepetitions(): iterable {
		yield 'columns' => ['<table:table-row><table:table-cell table:number-columns-repeated="1000"><text:p>%s</text:p></table:table-cell></table:table-row>'];
		yield 'rows' => ['<table:table-row table:number-rows-repeated="1000"><table:table-cell><text:p>%s</text:p></table:table-cell></table:table-row>'];
	}

	/**
	 * A 100,000-character cell repeated a thousand times would build ~100 MB: it is refused whole, within 64 MB of memory.
	 *
	 * @param string $row the row, with %s for the large text
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('largeRepetitions')]
	public function testLargeRepeatedTextIsRefusedWithinLowMemory(string $row): void {
		$this->assertLowMemoryResult('refused', $this->sheet('S', sprintf($row, str_repeat('x', 100000))));
	}

	/** The first row copy is counted once, including its exact separators and sheet heading. */
	public function testSingleCellByteBoundaryWithinLowMemory(): void {
		foreach ([900000, OdsText::MAX_BYTES - 6, OdsText::MAX_BYTES - 5, OdsText::MAX_BYTES - 4] as $length) {
			$bytes = strlen("## S\n") + $length;
			$expected = $bytes <= OdsText::MAX_BYTES ? (string)$bytes : 'refused';
			$this->assertLowMemoryResult($expected, $this->sheet('S', $this->row(str_repeat('x', $length))));
		}
	}

	/** Paragraph separators count toward the same cell budget, and malformed XML still wins after refusal. */
	public function testParagraphsShareOneBudgetWithinLowMemory(): void {
		$row = '<table:table-row>' . $this->oversizedParagraphCell() . '</table:table-row>';
		$this->assertLowMemoryResult('refused', $this->sheet('S', $row), '24M');
		$this->assertLowMemoryResult('malformed spreadsheet', $this->sheet('S', $row) . '<unclosed>');
	}

	/** The cell parser discards the oversized text before the row parser receives it. */
	public function testOversizedCellDiscardsTextBeforeRowAssembly(): void {
		$reader = new \XMLReader();
		self::assertTrue($reader->XML('<root ' . self::NS . '>' . $this->oversizedParagraphCell() . '</root>'));
		try {
			self::assertTrue($reader->read());
			self::assertTrue($reader->read());
			self::assertSame('table-cell', $reader->localName);
			$cell = new \ReflectionMethod(OdsText::class, 'cell');
			self::assertSame(0, strlen($cell->invoke(new OdsText(), $reader)));
		} finally {
			$reader->close();
		}
	}

	/** A successful size check cannot clear a refusal already recorded for the document. */
	public function testBufferRefusalIsSticky(): void {
		$extractor = new OdsText();
		$check = new \ReflectionMethod(OdsText::class, 'exceedsBuffer');
		self::assertFalse($check->invoke($extractor, OdsText::MAX_BYTES));
		self::assertTrue($check->invoke($extractor, OdsText::MAX_BYTES + 1));
		self::assertTrue($check->invoke($extractor, 0));
	}

	/** @return string a cell just above the byte ceiling after joining its paragraphs */
	private function oversizedParagraphCell(): string {
		$paragraph = '<text:p>' . str_repeat('x', 997) . '</text:p>';
		return '<table:table-cell>' . str_repeat($paragraph, 1601) . '</table:table-cell>';
	}

	/**
	 * Many small headings share the byte ceiling. A single heading that long is refused before it is read: its tag passes
	 * the tag ceiling of every document part ({@see \OCA\Mcp\Modules\Files\Office\OfficeLimits::MAX_TAG_BYTES}).
	 */
	public function testSheetHeadingsShareTheByteBudgetWithinLowMemory(): void {
		$this->assertLowMemoryResult('too_large: tag', $this->sheet(str_repeat('x', OdsText::MAX_BYTES - 3), ''));
		$sheet = $this->sheet(str_repeat('x', 95), '');
		$this->assertLowMemoryResult((string)(OdsText::MAX_BYTES - 2), str_repeat($sheet, 16000));
		$this->assertLowMemoryResult('refused', str_repeat($sheet, 16000) . $this->sheet('', ''));
	}

	/**
	 * @param string $expected result marker
	 * @param string $sheets table elements to read
	 * @param string $memoryLimit PHP memory ceiling in the subprocess
	 */
	private function assertLowMemoryResult(string $expected, string $sheets, string $memoryLimit = '64M'): void {
		$xml = '<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . self::NS . '><office:body><office:spreadsheet>'
			. $sheets . '</office:spreadsheet></office:body></office:document-content>';
		$input = tempnam(sys_get_temp_dir(), 'ods');
		file_put_contents($input, $xml);
		$script = '<?php require ' . var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true) . ';'
			. ' class_exists(\OCA\Mcp\L10n\Translator::class);'
			. ' try { echo strlen(\OCA\Mcp\Modules\Files\Extraction\OdsText::extract((string)file_get_contents($argv[1]))); }'
			. ' catch (\OCA\Mcp\Modules\Files\Extraction\SpreadsheetTooLarge $e) { echo "refused"; }'
			. ' catch (\RuntimeException $e) { echo $e->getMessage(); }';
		$runner = tempnam(sys_get_temp_dir(), 'odsrun');
		file_put_contents($runner, $script);
		try {
			exec(escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('memory_limit=' . $memoryLimit) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($input) . ' 2>&1', $output, $status);
		} finally {
			unlink($input);
			unlink($runner);
		}
		self::assertSame([0, $expected], [$status, implode("\n", $output)]);
	}

	/** Bidi overrides, isolates, marks and control characters never reach the text, in a sheet name or a cell. */
	public function testBidiAndControlsAreNeutralized(): void {
		$text = $this->read($this->sheet("Ab\u{202E}a\u{2066}\u{200F}", $this->row("x\u{202A}y\u{061C}z\u{200E}", 'a&#127;b&#x9F;c')));
		$display = \OCA\Mcp\Mcp\Tools\Results\DocumentDisplay::mark(['text' => $text]);
		self::assertSame("## Ab�a�\nx�y�z�\ta�b�c", $display['text']);
	}

	/** A document with a DTD is refused: no entity is declared, expanded or loaded. */
	public function testDocumentWithADtdIsRefused(): void {
		$xml = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><office:document-content ' . self::NS
			. '><office:body><office:spreadsheet>' . $this->sheet('S', $this->row('&e;')) . '</office:spreadsheet></office:body></office:document-content>';
		$result = (new ToolTextContent($this->extractor()))->fromBytes($this->zip($xml), 'x.ods', TextExtractor::ODS);
		self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason']]);
	}

	/** The extension or the MIME type is enough, and the text reads as plain text. */
	public function testRecognizedByExtensionOrMime(): void {
		self::assertTrue(TextExtractor::canExtract('a.ods', 'application/octet-stream'));
		self::assertTrue(TextExtractor::canExtract('a', TextExtractor::ODS));
		self::assertSame('text/plain', TextExtractor::textMime('a.ods', TextExtractor::ODS));
		$result = (new ToolTextContent($this->extractor()))->fromBytes($this->ods($this->sheet('S', $this->row('ok'))), 'a.ods', 'application/octet-stream');
		self::assertSame(['## S' . "\nok", 'ods', 'document_extraction'], [$result['text'], $result['extraction_method'], $result['lossless_reason']]);
	}

	/** @param string $xml sheets @return string the text files_read returns */
	private function read(string $xml): string {
		return $this->extractor()->extractBytes($this->ods($xml), 'planilha.ods', TextExtractor::ODS, throwOnFailure: true);
	}

	/** @param string $name sheet @param string $rows rows @return string one table:table */
	private function sheet(string $name, string $rows): string {
		return '<table:table table:name="' . htmlspecialchars($name, ENT_XML1) . '">' . $rows . '</table:table>';
	}

	/** @param string ...$cells texts @return string one row of text cells */
	private function row(string ...$cells): string {
		return '<table:table-row>' . implode('', array_map(static fn (string $c): string => '<table:table-cell><text:p>' . $c . '</text:p></table:table-cell>', $cells)) . '</table:table-row>';
	}

	/** @param string $sheets table:table elements @return string a real .ods archive */
	private function ods(string $sheets): string {
		return $this->zip('<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . self::NS . '><office:body><office:spreadsheet>'
			. $sheets . '</office:spreadsheet></office:body></office:document-content>');
	}

	/** @param string $content content.xml @return string the archive bytes, with the OpenDocument mimetype entry first */
	private function zip(string $content): string {
		$path = tempnam(sys_get_temp_dir(), 'ods');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('mimetype', TextExtractor::ODS);
		$zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
		$zip->addFromString('content.xml', $content);
		$zip->addFromString('META-INF/manifest.xml', '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0"/>');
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
