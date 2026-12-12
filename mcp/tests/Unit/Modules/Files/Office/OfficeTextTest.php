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
		self::assertSame([['name' => 'Plano', 'range' => 'A1:D4', 'type' => 'worksheet'], ['name' => 'Vazia', 'range' => null, 'type' => 'worksheet']], $result['sheets']);
		self::assertSame(['xlsx', XlsxText::DATE_NOTE], [$result['extraction_method'], $result['note']]);
	}

	/** A break inside a cell stays on its row, and bidi or control characters never reach the text. */
	public function testXlsxCellTextIsFlatAndNeutralized(): void {
		$sheet = '<row r="1"><c r="A1" t="inlineStr"><is><t xml:space="preserve">linha 1' . "\n" . "linha\u{202E}2\t" . '&#127;</t></is></c></row>';
		$extracted = $this->tool($this->xlsx(["S\u{2066}x" => $sheet]), 'a.xlsx');
		$display = \OCA\Mcp\Mcp\Tools\Results\DocumentDisplay::mark($extracted);
		self::assertSame("## S�x\nlinha 1 / linha�2 �", $display['text']);
		self::assertSame('document_extraction', $display['lossless_reason']);
		self::assertArrayHasKey('literalness_notice', $display);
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

	/** An empty row LibreOffice writes for a custom height keeps its place: A3 stays on the third line, like in ODS. */
	public function testEmptyRowElementsKeepTheGap(): void {
		$sheet = '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row><row r="2" ht="30" customHeight="1"/>'
			. '<row r="3" ht="12"><c r="A3" t="inlineStr"><is><t>c</t></is></c><c r="B3"><v>3</v></c></row><row r="4" customHeight="1"><c r="A4" s="1"/></row>';
		$result = $this->tool($this->xlsx(['S' => $sheet]), 'gap.xlsx');
		self::assertSame("## S\na\n\nc\t3", $result['text']);
		self::assertSame([['name' => 'S', 'range' => 'A1:B3', 'type' => 'worksheet']], $result['sheets']);
	}

	/** ISO Strict packages (purl.oclc.org namespaces) read like transitional ones; an unknown namespace is refused, never empty. */
	public function testStrictNamespacesReadAndUnknownOnesAreRefused(): void {
		$xlsx = $this->xlsx(['S' => '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1"><v>2</v></c></row>'], ['<t>Strict</t>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'Strict'), OoxmlFixture::shape('body', 'nota')]]);
		self::assertSame("## S\nStrict\t2", $this->tool(OoxmlFixture::strict($xlsx), 's.xlsx')['text']);
		self::assertSame("## Slide 1\nStrict\nNotes:\nnota", $this->tool(OoxmlFixture::strict($pptx), 's.pptx')['text']);
		foreach (['x.xlsx' => $xlsx, 'x.pptx' => $pptx] as $name => $bytes) {
			$unknown = OoxmlFixture::strict($bytes, 'urn:unknown:');
			$result = $this->tool($unknown, $name);
			self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $name);
		}
	}

	/** A relationship part whose root is not OPC Relationships is refused, never read as an empty list: no empty success. */
	public function testRelationshipPartsInAnUnknownNamespaceAreRefused(): void {
		$opc = 'http://schemas.openxmlformats.org/package/2006/relationships';
		$xlsx = $this->xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'a'), null]]);
		foreach (['x.xlsx' => [$xlsx, 'xl/_rels/workbook.xml.rels'], 'x.pptx' => [$pptx, 'ppt/_rels/presentation.xml.rels'], 'y.pptx' => [$pptx, '_rels/.rels']] as $name => [$bytes, $part]) {
			$zip = new \ZipArchive();
			$path = (string)tempnam(sys_get_temp_dir(), 'rels');
			file_put_contents($path, $bytes);
			$zip->open($path);
			$rels = str_replace($opc, 'urn:unknown:relationships', (string)$zip->getFromName($part));
			$zip->close();
			unlink($path);
			$result = $this->tool(OoxmlFixture::replace($bytes, [$part => $rels]), $name);
			self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $name . ' ' . $part);
		}
	}

	/** A workbook on the 1904 date system says so in its note: serial numbers count days since 1904-01-01 there. */
	public function testDateNoteFollowsTheWorkbookDateSystem(): void {
		$xlsx = $this->xlsx(['S' => '<row r="1"><c r="A1"><v>1</v></c></row>']);
		$path = (string)tempnam(sys_get_temp_dir(), 'wb');
		file_put_contents($path, $xlsx);
		$zip = new \ZipArchive();
		$zip->open($path);
		$workbook = (string)$zip->getFromName('xl/workbook.xml');
		$zip->close();
		unlink($path);
		// date1904 is an xs:boolean: true or 1, whitespace collapsed; "on" belongs to WordprocessingML's ST_OnOff, not here.
		foreach (['1' => XlsxText::DATE_NOTE_1904, 'true' => XlsxText::DATE_NOTE_1904, ' true ' => XlsxText::DATE_NOTE_1904, "\t1\n" => XlsxText::DATE_NOTE_1904,
			'on' => XlsxText::DATE_NOTE, '0' => XlsxText::DATE_NOTE, 'false' => XlsxText::DATE_NOTE, 'off' => XlsxText::DATE_NOTE] as $value => $note) {
			$book = str_replace('<sheets>', '<workbookPr date1904="' . $value . '"/><sheets>', $workbook);
			self::assertSame($note, $this->tool(OoxmlFixture::replace($xlsx, ['xl/workbook.xml' => $book]), 'd.xlsx')['note'], (string)$value);
		}
		self::assertSame(XlsxText::DATE_NOTE, $this->tool($xlsx, 'd.xlsx')['note'], 'no workbookPr');
		self::assertStringContainsString('1904-01-01', XlsxText::DATE_NOTE_1904);
	}

	/**
	 * A Relationship element outside the OPC namespace under a valid root is refused, and a sheet or slide that points
	 * at no relationship is refused too: neither reads as an empty success, in transitional or Strict packages.
	 */
	public function testForeignRelationshipsAndDanglingReferencesAreRefused(): void {
		$opc = 'http://schemas.openxmlformats.org/package/2006/relationships';
		$xlsx = $this->xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'a'), null]]);
		foreach (['transitional' => static fn (string $b): string => $b, 'Strict' => static fn (string $b): string => OoxmlFixture::strict($b)] as $variant => $make) {
			foreach (['x.xlsx' => [$make($xlsx), 'xl/_rels/workbook.xml.rels'], 'x.pptx' => [$make($pptx), 'ppt/_rels/presentation.xml.rels']] as $name => [$bytes, $part]) {
				$rels = self::partOf($bytes, $part);
				$foreign = preg_replace('/<Relationship\b/', '<Relationship xmlns="urn:unknown:relationships"', $rels, 1);
				$dangling = (string)preg_replace('/<Relationship [^>]*(worksheet|\/slide")[^>]*\/>/', '', $rels);
				self::assertNotSame($rels, $dangling, $name . ': the sheet or slide relationship was removed');
				foreach (['foreign Relationship' => $foreign, 'dangling reference' => $dangling] as $case => $content) {
					$result = $this->tool(OoxmlFixture::replace($bytes, [$part => (string)$content]), $name);
					self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $variant . ' ' . $name . ': ' . $case);
				}
			}
		}
		self::assertStringContainsString($opc, self::partOf($xlsx, 'xl/_rels/workbook.xml.rels'));
	}

	/**
	 * Markup compatibility (MCE) in a relationship part is not supported: a part with any MCE attribute (mc:Ignorable,
	 * mc:ProcessContent, mc:MustUnderstand) or element (mc:AlternateContent) is refused with its own notice, reported as
	 * extraction_failed, never read as an empty or partial list. Comments and whitespace are not MCE and still read.
	 *
	 * @return iterable<string,array{string,bool}> the new relationship part, {REL} standing for its relationships, and whether it reads
	 */
	public static function relationshipMarkup(): iterable {
		$mc = 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"';
		$opc = 'xmlns="http://schemas.openxmlformats.org/package/2006/relationships"';
		yield 'mc:Ignorable' => ['<Relationships ' . $opc . ' ' . $mc . ' xmlns:x="urn:x" mc:Ignorable="x">{REL}</Relationships>', false];
		yield 'mc:ProcessContent' => ['<Relationships ' . $opc . ' ' . $mc . ' xmlns:x="urn:x" mc:Ignorable="x" mc:ProcessContent="x:Wrap">{REL}</Relationships>', false];
		yield 'mc:MustUnderstand' => ['<Relationships ' . $opc . ' ' . $mc . ' mc:MustUnderstand="">{REL}</Relationships>', false];
		yield 'mc:AlternateContent with a Fallback' => ['<Relationships ' . $opc . ' xmlns:x="urn:x"><mc:AlternateContent ' . $mc . '><mc:Choice Requires="x"/><mc:Fallback>{REL}</mc:Fallback></mc:AlternateContent></Relationships>', false];
		yield 'empty mc:AlternateContent beside the list' => ['<Relationships ' . $opc . '>{REL}<mc:AlternateContent ' . $mc . '/></Relationships>', false];
		yield 'an MCE attribute on a Relationship' => ['<Relationships ' . $opc . ' ' . $mc . '>{REL mc:Ignorable=""}</Relationships>', false];
		yield 'comments and whitespace' => ["<Relationships " . $opc . ">\n  <!-- c -->\n  {REL}\n</Relationships>\n", true];
	}

	/** @param string $template the new relationship part @param bool $reads whether it still reads */
	#[\PHPUnit\Framework\Attributes\DataProvider('relationshipMarkup')]
	public function testMarkupCompatibilityInRelationshipPartsIsRefused(string $template, bool $reads): void {
		$xlsx = $this->xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>célula</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'texto'), OoxmlFixture::shape('body', 'nota')]]);
		$cases = ['xl/_rels/workbook.xml.rels' => [$xlsx, 'x.xlsx', 'célula'], '_rels/.rels' => [$pptx, 'x.pptx', 'texto'],
			'ppt/_rels/presentation.xml.rels' => [$pptx, 'y.pptx', 'texto'], 'ppt/slides/_rels/slide1.xml.rels' => [$pptx, 'z.pptx', 'nota']];
		foreach (['transitional' => static fn (string $b): string => $b, 'Strict' => static fn (string $b): string => OoxmlFixture::strict($b)] as $variant => $make) {
			foreach ($cases as $part => [$bytes, $name, $text]) {
				$bytes = $make($bytes);
				preg_match_all('/<Relationship\b[^>]*\/>/', self::partOf($bytes, $part), $found);
				$all = implode('', $found[0]);
				$rels = '<?xml version="1.0" encoding="UTF-8"?>' . strtr($template, ['{REL}' => $all, '{REL mc:Ignorable=""}' => (string)preg_replace('/<Relationship\b/', '<Relationship mc:Ignorable=""', $all, 1)]);
				$result = $this->tool(OoxmlFixture::replace($bytes, [$part => $rels]), $name);
				$reads
					? self::assertStringContainsString($text, $result['text'], $variant . ' ' . $part)
					: self::assertSame(['', 'extraction_failed', \OCA\Mcp\Modules\Files\Presentation\ReadingMessages::documentCompatibility()],
						[$result['text'], $result['lossless_reason'] ?? null, $result['notice'] ?? null], $variant . ' ' . $part);
			}
		}
	}

	/** @param string $bytes a package @param string $part one of its parts @return string that part */
	private static function partOf(string $bytes, string $part): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'part');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$content = (string)$zip->getFromName($part);
		$zip->close();
		unlink($path);
		return $content;
	}

	/**
	 * The date notes state the serial systems exactly: in 1900, serial 1 is 1900-01-01 and serial 60 the 1900-02-29 that
	 * never existed, so later serials count from 1899-12-30; in 1904, serials count from 1904-01-01. A cell stored as a
	 * date (t="d") keeps its ISO date, and both notes say so.
	 */
	public function testDateNotesStateTheSerialSystemsAndIsoCells(): void {
		foreach (['1900-01-01', 'serial 60', '1900-02-29', '1899-12-30', 't="d"'] as $fact) {
			self::assertStringContainsString($fact, XlsxText::DATE_NOTE, $fact);
		}
		foreach (['1904-01-01', 't="d"'] as $fact) {
			self::assertStringContainsString($fact, XlsxText::DATE_NOTE_1904, $fact);
		}
		$sheet = '<row r="1"><c r="A1" t="d"><v>2026-12-08T09:30:00</v></c><c r="B1"><v>46364.395833333336</v></c></row>';
		self::assertSame("## S\n2026-12-08T09:30:00\t46364.395833333336", $this->tool($this->xlsx(['S' => $sheet]), 'd.xlsx')['text']);
	}

	/**
	 * The 1900 date system differs by conformance: a transitional workbook keeps Excel's legacy count (serial 1 is
	 * 1900-01-01 and serial 60 the 1900-02-29 that never existed), a Strict one counts from 1899-12-30 throughout
	 * (ECMA-376-1:2016 18.17.4.1). The note follows the workbook; the serials 1, 59, 60, 61 and a modern one stay as
	 * stored, and each date a note states matches its rule.
	 */
	public function testThe1900NoteFollowsTheConformance(): void {
		$serials = [1 => ['1900-01-01', '1899-12-31'], 59 => ['1900-02-28', '1900-02-27'], 60 => ['1900-02-29', '1900-02-28'],
			61 => ['1900-03-01', '1900-03-01'], 45634 => ['2024-12-08', '2024-12-08']];
		foreach ($serials as $serial => [$transitional, $strict]) {
			self::assertSame($transitional, self::legacy1900($serial), 'transitional ' . $serial);
			self::assertSame($strict, (new \DateTimeImmutable('1899-12-30'))->modify('+' . $serial . ' days')->format('Y-m-d'), 'Strict ' . $serial);
		}
		foreach (['serial 1 is 1900-01-01', 'serial 60 is 1900-02-29'] as $fact) {
			self::assertStringContainsString($fact, XlsxText::DATE_NOTE);
		}
		foreach (['1899-12-30', 'serial 1 is 1899-12-31', 'serial 60 is 1900-02-28', 't="d"'] as $fact) {
			self::assertStringContainsString($fact, XlsxText::DATE_NOTE_STRICT);
		}
		$row = '<row r="1">' . implode('', array_map(static fn (int $s, int $i): string => '<c r="' . chr(65 + $i) . '1"><v>' . $s . '</v></c>', array_keys($serials), range(0, 4))) . '</row>';
		$xlsx = $this->xlsx(['S' => $row]);
		foreach ([[$xlsx, XlsxText::DATE_NOTE], [OoxmlFixture::strict($xlsx), XlsxText::DATE_NOTE_STRICT]] as [$bytes, $note]) {
			$result = $this->tool($bytes, 's.xlsx');
			self::assertSame(["## S\n1\t59\t60\t61\t45634", $note], [$result['text'], $result['note']]);
		}
		$book1904 = str_replace('<sheets>', '<workbookPr date1904="1"/><sheets>', self::partOf(OoxmlFixture::strict($xlsx), 'xl/workbook.xml'));
		self::assertSame(XlsxText::DATE_NOTE_1904, $this->tool(OoxmlFixture::replace(OoxmlFixture::strict($xlsx), ['xl/workbook.xml' => $book1904]), 's.xlsx')['note']);
	}

	/** @param int $serial a 1900 serial in Excel's legacy count @return string its date; 60 is the 1900-02-29 that never was */
	private static function legacy1900(int $serial): string {
		if ($serial === 60) {
			return '1900-02-29';
		}
		return (new \DateTimeImmutable('1899-12-' . ($serial < 60 ? '31' : '30')))->modify('+' . $serial . ' days')->format('Y-m-d');
	}

	/**
	 * A shared-string cell whose index cannot be resolved refuses the workbook instead of reading as empty: with no
	 * shared-strings table (its relationship has a foreign type that only ends like sharedStrings), or with an index past
	 * the table, in transitional and Strict packages. Resolvable indexes still read.
	 */
	public function testUnresolvedSharedStringsAreRefused(): void {
		$sheet = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>';
		$xlsx = $this->xlsx(['S' => $sheet], ['<t>um</t>', '<t>dois</t>']);
		$noTable = OoxmlFixture::replace($xlsx, ['xl/_rels/workbook.xml.rels' => str_replace(OoxmlFixture::REL . '/sharedStrings', 'http://example.com/x/sharedStrings',
			self::partOf($xlsx, 'xl/_rels/workbook.xml.rels'))]);
		$pastTheTable = $this->xlsx(['S' => $sheet . '<row r="2"><c r="A2" t="s"><v>2</v></c></row>'], ['<t>um</t>', '<t>dois</t>']);
		$notAnIndex = $this->xlsx(['S' => '<row r="1"><c r="A1" t="s"><v>x</v></c></row>'], ['<t>um</t>']);
		$selfClosed = $this->xlsx(['S' => '<row r="1"><c r="A1" t="s"/><c r="B1" t="inlineStr"><is><t>b</t></is></c></row>'], ['<t>um</t>']);
		$noValue = $this->xlsx(['S' => '<row r="1"><c r="A1" t="s"><f>A2</f></c></row>'], ['<t>um</t>']);
		$emptyString = $this->xlsx(['S' => '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>b</t></is></c></row>'], ['<t></t>']);
		foreach (['transitional' => static fn (string $b): string => $b, 'Strict' => static fn (string $b): string => OoxmlFixture::strict($b)] as $variant => $make) {
			self::assertSame("## S\num\tdois", $this->tool($make($xlsx), 'ok.xlsx')['text'], $variant);
			self::assertSame("## S\n\tb", $this->tool($make($emptyString), 'e.xlsx')['text'], $variant . ': a valid index to an empty string reads');
			foreach (['no shared-strings table' => $noTable, 'index past the table' => $pastTheTable, 'not an index' => $notAnIndex,
				'self-closed cell' => $selfClosed, 'cell without a value' => $noValue] as $case => $bytes) {
				$result = $this->tool($make($bytes), 'x.xlsx');
				self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $variant . ' ' . $case);
			}
		}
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
		for ($i = 0; $i < 30; $i++) { // each name within the tag ceiling, all of them past the byte ceiling
			$sheets[bin2hex(random_bytes(30000))] = '';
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
		$display = \OCA\Mcp\Mcp\Tools\Results\DocumentDisplay::mark($result);
		self::assertSame("## Slide 1\nAbertura\nPonto� 1\nPonto 2\nNotes:\nFalar devagar\n\n## Slide 2\nLinha 1 / Linha 2\nCélula", $display['text']);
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
	 * @param string $bytes the file
	 * @param string $kind xlsx or pptx
	 * @param bool $rss whether to append " rss+N", the growth of the resident memory during the read, in MiB
	 * @return array{0:int,1:string} exit status and what it printed ({@see OoxmlFixture::readInLowMemory()})
	 */
	private function lowMemory(string $bytes, string $kind, bool $rss = false): array {
		return OoxmlFixture::readInLowMemory($bytes, $kind, $rss);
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
