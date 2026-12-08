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
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\XlsxText;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * OF-0: XLSX and PPTX read as text in files_read, its versions and nc://files, from real packages built here: sheets and
 * rows with tabs, shared and inline strings, booleans and stored numbers with the date note, gaps, the A1 range of each
 * sheet; slides in presentation order with their notes; the ceilings and the refusals of an encrypted file.
 */
final class OfficeTextTest extends TestCase {
	/** Sheets in workbook order; shared, inline, boolean and numeric cells; gaps kept, trailing empties dropped; A1 ranges. */
	public function testXlsxSheetsRowsAndCells(): void {
		$sheet1 = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
			. '<row r="2"><c r="A2" t="inlineStr"><is><t>Café</t></is></c><c r="C2"><v>45634</v></c><c r="D2" t="b"><v>1</v></c><c r="E2"/></row>'
			. '<row r="4"><c r="B4" t="str"><v>=soma</v></c></row><row r="9"/>';
		$result = $this->tool($this->xlsx(['Plano' => $sheet1, 'Vazia' => ''], ['<t>Item</t>', '<r><t>Qt</t></r><r><t>d</t></r><rPh><t>ignored</t></rPh>']), 'a.xlsx');
		self::assertSame("## Plano\nItem\tQtd\nCafé\t\t45634\tTRUE\n\n\t=soma\n\n## Vazia", $result['text']);
		self::assertSame([['name' => 'Plano', 'range' => 'A1:D4'], ['name' => 'Vazia', 'range' => null]], $result['sheets']);
		self::assertSame(['xlsx', XlsxText::DATE_NOTE], [$result['extraction_method'], $result['note']]);
	}

	/** A break inside a cell stays on its row, and bidi or control characters never reach the text. */
	public function testXlsxCellTextIsFlatAndNeutralized(): void {
		$sheet = '<row r="1"><c r="A1" t="inlineStr"><is><t xml:space="preserve">linha 1' . "\n" . "linha\u{202E}2\t" . '&#127;</t></is></c></row>';
		self::assertSame("## Sx\nlinha 1 / linha2", $this->tool($this->xlsx(["S\u{2066}x" => $sheet]), 'a.xlsx')['text']);
	}

	/** `_xHHHH_` escapes of shared, inline and formula strings are decoded; `_x005F_` keeps a literal escape; pairs join. */
	public function testXlsxEscapesAreDecoded(): void {
		$sheet = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>B_x0042__x0009_</t></is></c>'
			. '<c r="C1" t="str"><v>_x005F_x0041_</v></c><c r="D1" t="inlineStr"><is><t>_xD83D__xDE00_ _xD800_</t></is></c></row>';
		$result = $this->tool($this->xlsx(['S' => $sheet], ['<t>A_x0041_x</t>']), 'e.xlsx');
		self::assertSame("## S\nAAx\tBB\t_x0041_\t\u{1F600} \u{FFFD}", $result['text']);
	}

	/** CDATA sections are text: in shared strings, inline strings, stored values and slide paragraphs alike. */
	public function testCdataIsReadAsText(): void {
		$sheet = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t><![CDATA[in<line]]></t></is></c>'
			. '<c r="C1" t="str"><v><![CDATA[fórmula]]></v></c></row>';
		self::assertSame("## S\nhello & bye\tin<line\tfórmula", $this->tool($this->xlsx(['S' => $sheet], ['<t><![CDATA[hello & bye]]></t>']), 'c.xlsx')['text']);
		$pptx = OoxmlFixture::pptx([['<p:sp><p:txBody><a:p><a:r><a:t><![CDATA[a < b]]></a:t></a:r></a:p></p:txBody></p:sp>', null]]);
		self::assertSame("## Slide 1\na < b", $this->tool($pptx, 'c.pptx')['text']);
	}

	/** A cell in a far column of many rows passes the cell ceiling: the whole text is refused, never cut. */
	public function testXlsxCeilingRefusesTheWholeText(): void {
		$rows = '';
		for ($r = 1; $r <= 13; $r++) {
			$rows .= '<row r="' . $r . '"><c r="XFD' . $r . '" t="inlineStr"><is><t>x</t></is></c></row>';
		}
		$result = $this->tool($this->xlsx(['S' => $rows]), 'big.xlsx');
		self::assertSame(['', 'spreadsheet_too_large', ReadingMessages::spreadsheetTooLarge()],
			[$result['text'], $result['lossless_reason'], $result['notice']]);
	}

	/** One shared string of 100,000 characters in thousands of cells passes the byte ceiling within 64 MB, refused whole. */
	public function testXlsxLargeRepeatedTextIsRefusedWithinLowMemory(): void {
		$rows = '';
		for ($r = 1; $r <= 1000; $r++) {
			$rows .= '<row r="' . $r . '"><c r="A' . $r . '" t="s"><v>0</v></c></row>';
		}
		self::assertSame([0, 'refused'], $this->lowMemory($this->xlsx(['S' => $rows], ['<t>' . str_repeat('x', 100000) . '</t>']), 'xlsx'));
	}

	/** 19,000 rows of 100 bytes each pass the byte ceiling within 64 MB: every fragment is counted before it is kept. */
	public function testXlsxNineteenThousandRowsAreRefusedWithinLowMemory(): void {
		$rows = '';
		for ($r = 1; $r <= 19000; $r++) {
			$rows .= '<row r="' . $r . '"><c r="A' . $r . '" t="inlineStr"><is><t>' . str_repeat('y', 100) . '</t></is></c></row>';
		}
		self::assertSame([0, 'refused'], $this->lowMemory($this->xlsx(['S' => $rows]), 'xlsx'));
	}

	/** Sheet names and shared strings count too: long names alone, or large unused shared strings, pass the ceiling. */
	public function testXlsxSheetNamesAndSharedStringsAreCounted(): void {
		$sheets = [];
		for ($i = 0; $i < 20; $i++) {
			$sheets[bin2hex(random_bytes(50000))] = '';
		}
		self::assertSame('spreadsheet_too_large', $this->tool($this->xlsx($sheets), 'names.xlsx')['lossless_reason']);
		$strings = array_map(static fn () => '<t>' . bin2hex(random_bytes(50000)) . '</t>', range(1, 20));
		self::assertSame('spreadsheet_too_large', $this->tool($this->xlsx(['S' => ''], $strings), 'strings.xlsx')['lossless_reason']);
	}

	/** 19,000 paragraphs of 100 bytes each in one slide pass the byte ceiling within 64 MB, refused whole. */
	public function testPptxNineteenThousandParagraphsAreRefusedWithinLowMemory(): void {
		$paragraphs = array_fill(0, 19000, str_repeat('z', 100));
		self::assertSame([0, 'refused'], $this->lowMemory(OoxmlFixture::pptx([[OoxmlFixture::shape('', ...$paragraphs), null]]), 'pptx'));
		$result = $this->tool(OoxmlFixture::pptx([[OoxmlFixture::shape('', ...$paragraphs), null]]), 'big.pptx');
		self::assertSame(['', 'document_too_large', ReadingMessages::documentTooLarge()], [$result['text'], $result['lossless_reason'], $result['notice']]);
	}

	/**
	 * libxml keeps processing instructions and comments until their parent closes, outside PHP's memory limit: a flood of
	 * them is refused on the bytes before any reader, so the real memory of the process (RSS) barely grows.
	 */
	public function testMarkupFloodIsRefusedBeforeAnyReader(): void {
		$pis = '';
		$comments = [];
		for ($i = 0; $i < 700000; $i++) {
			$pis .= '<?p' . bin2hex(random_bytes(4)) . '?>';
			$i < 200000 && $comments[] = '<!--' . bin2hex(random_bytes(4)) . '-->';
		}
		$xlsx = $this->xlsx(['S' => '<row r="1">' . $pis . '<c r="A1" t="inlineStr"><is><t>x</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([['<p:sp><p:txBody><a:p>' . implode('', $comments) . '<a:r><a:t>x</a:t></a:r></a:p></p:txBody></p:sp>', null]]);
		foreach (['xlsx' => $xlsx, 'pptx' => $pptx] as $kind => $bytes) {
			[$status, $output] = $this->lowMemory($bytes, $kind, true);
			self::assertSame(0, $status, $output);
			self::assertMatchesRegularExpression('/^refused rss\+(\d+)$/', $output, $kind);
			self::assertLessThan(24, (int)substr($output, strlen('refused rss+')), $kind . ': RSS growth in MiB');
		}
	}

	/** Slides in presentation order, not file order; tables and line breaks; notes without slide number or date. */
	public function testPptxSlidesAndNotes(): void {
		$table = '<p:graphicFrame><a:graphic><a:graphicData><a:tbl><a:tr><a:tc><a:txBody><a:p><a:r><a:t>Célula</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
		$broken = '<p:sp><p:txBody><a:p><a:r><a:t>Linha 1</a:t></a:r><a:br/><a:r><a:t>Linha 2</a:t></a:r></a:p><a:p/></p:txBody></p:sp>';
		$pptx = OoxmlFixture::pptx([
			[OoxmlFixture::shape('title', 'Abertura') . OoxmlFixture::shape('', "Ponto\u{202E} 1", 'Ponto 2'), OoxmlFixture::shape('body', 'Falar devagar') . OoxmlFixture::shape('sldNum', '1') . OoxmlFixture::shape('dt', '08/12')],
			[$broken . $table, null],
		]);
		$result = $this->tool($pptx, 'deck.pptx');
		self::assertSame("## Slide 1\nAbertura\nPonto 1\nPonto 2\nNotes:\nFalar devagar\n\n## Slide 2\nLinha 1 / Linha 2\nCélula", $result['text']);
		self::assertSame('pptx', $result['extraction_method']);
		self::assertSame($result['text'], $this->extractor()->extractBytes($pptx, 'deck.pptx', OfficeDocumentText::PPTX), 'nc://files reads the same text');
	}

	/** An encrypted or password-protected file reads as such, with no text. */
	public function testEncryptedFileIsRefused(): void {
		$result = $this->tool("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504), 'secret.xlsx');
		self::assertSame(['', 'encrypted', ReadingMessages::documentEncrypted()], [$result['text'], $result['lossless_reason'], $result['notice']]);
		self::assertSame(ReadingMessages::documentEncrypted(), $this->extractor()->extractBytes("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 'secret.pptx', OfficeDocumentText::PPTX));
	}

	/** Extension or MIME type is enough; the text reads as plain text. */
	public function testRecognizedByExtensionOrMime(): void {
		foreach (['a.xlsx' => 'application/octet-stream', 'a' => OfficeDocumentText::XLSX, 'b.pptx' => '', 'b' => OfficeDocumentText::PPTX] as $name => $mime) {
			self::assertTrue(TextExtractor::canExtract($name, $mime), $name);
			self::assertSame('text/plain', TextExtractor::textMime($name, $mime), $name);
		}
	}

	/**
	 * Reads the file in a PHP of its own with memory_limit=64M.
	 *
	 * @param string $bytes the file
	 * @param string $kind xlsx or pptx
	 * @param bool $rss whether to append " rss+N": the growth of the resident memory during the read, in MiB
	 * @return array{0:int,1:string} exit status and what it printed: "refused", "extracted" or the fatal error
	 */
	private function lowMemory(string $bytes, string $kind, bool $rss = false): array {
		$input = tempnam(sys_get_temp_dir(), 'ooxml');
		file_put_contents($input, $bytes);
		$script = '<?php require ' . var_export(dirname(__DIR__, 4) . '/bootstrap.php', true) . ';'
			. ' $bytes = (string)file_get_contents($argv[1]); $unit = PHP_OS_FAMILY === "Darwin" ? 1 : 1024; $before = getrusage()["ru_maxrss"] * $unit;'
			. ' register_shutdown_function(static function () use ($argv, $before, $unit): void { if (($argv[3] ?? "") === "rss") {'
			. ' echo " rss+" . intdiv(max(0, getrusage()["ru_maxrss"] * $unit - $before), 1048576); } });'
			. ' $temp = new class implements \\OCP\\ITempManager { public function getTemporaryFile($postFix = ""): string|false { return tempnam(sys_get_temp_dir(), "x"); }'
			. ' public function getTemporaryFolder($postFix = ""): string|false { return false; } public function clean(): void {} public function cleanOld(): void {} public function getTempBaseDir(): string { return sys_get_temp_dir(); } };'
			. ' try { (new \\OCA\\Mcp\\Modules\\Files\\Office\\OfficeDocumentText(new \\OCA\\Mcp\\Modules\\Files\\Office\\OfficePackages($temp)))->read($bytes, $argv[2]); echo "extracted"; }'
			. ' catch (\\OCA\\Mcp\\Modules\\Files\\Extraction\\SpreadsheetTooLarge $e) { echo "refused"; }'
			. ' catch (\\OCA\\Mcp\\Modules\\Files\\Office\\OfficeRefusal $e) { echo $e->reason === "too_large" ? "refused" : $e->reason; }';
		$runner = tempnam(sys_get_temp_dir(), 'xrun');
		file_put_contents($runner, $script);
		try {
			exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M ' . escapeshellarg($runner) . ' ' . escapeshellarg($input) . ' ' . escapeshellarg($kind) . ($rss ? ' rss' : '') . ' 2>&1', $output, $status);
		} finally {
			unlink($input);
			unlink($runner);
		}
		return [$status, implode("\n", $output)];
	}

	/** @param array<string,string> $sheets name => sheetData @param list<string> $strings shared strings @return string XLSX bytes */
	private function xlsx(array $sheets, array $strings = []): string {
		return OoxmlFixture::xlsx($sheets, $strings);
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
