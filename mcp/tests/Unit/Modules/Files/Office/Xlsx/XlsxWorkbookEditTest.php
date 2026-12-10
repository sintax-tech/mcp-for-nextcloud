<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellRef;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellShown;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;
use OCA\Mcp\Modules\Files\Office\XlsxText;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * OF-2 over real workbooks: values land in the right type, style and place; the sharedStrings, styles and every other
 * part stay byte for byte; the workbook asks for a recalculation on open; every refusal happens before anything is
 * built; and the new package reads back through the OF-0 reader.
 */
final class XlsxWorkbookEditTest extends TestCase {
	/** A sheet with a shared string, a styled number, a boolean, an inline string and a formula. */
	private const DATA = '<row r="1" spans="1:3"><c r="A1" t="s"><v>0</v></c><c r="B1" s="2"><v>10</v></c><c r="C1" t="b"><v>1</v></c></row>'
		. '<row r="3" spans="1:3"><c r="A3" t="inlineStr"><is><t>old</t></is></c><c r="C3" s="1"><f>B1*2</f><v>20</v></c></row>';

	public function testWritesTypedValuesKeepingStylesAndOtherPartsByteForByte(): void {
		$original = XlsxEditFixture::xlsx(['Plan' => XlsxEditFixture::sheet(self::DATA)], ['Nome']);
		$edit = $this->edit()->apply($original, 'plan', $this->cells(['A1' => 'Novo <&> "x"', 'B1' => 12.5, 'C1' => false, 'B3' => 7, 'E2' => '  dois  ']), true);

		self::assertSame('Plan', $edit['sheet']);
		self::assertFalse($edit['macros']);
		self::assertSame([
			['cell' => 'A1', 'before' => XlsxCellShown::of('text', 'Nome'), 'after' => XlsxCellShown::of('text', 'Novo <&> "x"')],
			['cell' => 'B1', 'before' => XlsxCellShown::of('number', '10'), 'after' => XlsxCellShown::of('number', '12.5')],
			['cell' => 'C1', 'before' => XlsxCellShown::of('boolean', 'TRUE'), 'after' => XlsxCellShown::of('boolean', 'FALSE')],
			['cell' => 'B3', 'before' => XlsxCellShown::of('empty', ''), 'after' => XlsxCellShown::of('number', '7')],
			['cell' => 'E2', 'before' => XlsxCellShown::of('empty', ''), 'after' => XlsxCellShown::of('text', '  dois  ')],
		], $edit['cells']);

		$before = $this->parts($original);
		$after = $this->parts($edit['bytes']);
		self::assertSame(array_keys($before), array_keys($after));
		foreach ($before as $name => $content) {
			if (!in_array($name, ['xl/worksheets/sheet1.xml', 'xl/workbook.xml'], true)) {
				self::assertSame($content, $after[$name], $name);
			}
		}
		$sheet = $after['xl/worksheets/sheet1.xml'];
		self::assertStringContainsString('<c r="A1" t="inlineStr"><is><t xml:space="preserve">Novo &lt;&amp;&gt; "x"</t></is></c>', $sheet);
		self::assertStringContainsString('<c r="B1" s="2"><v>12.5</v></c>', $sheet);
		self::assertStringContainsString('<c r="C1" t="b"><v>0</v></c>', $sheet);
		self::assertStringContainsString('</row><row r="2"><c r="E2" t="inlineStr">', $sheet, 'row 2 created between 1 and 3');
		self::assertMatchesRegularExpression('#<c r="A3" t="inlineStr"><is><t>old</t></is></c><c r="B3"><v>7</v></c><c r="C3" s="1"><f>B1\*2</f>#', $sheet);
		self::assertStringContainsString('<dimension ref="A1:E3"/>', $sheet);
		self::assertStringContainsString('<calcPr calcId="191029" fullCalcOnLoad="1"/>', $after['xl/workbook.xml']);

		$read = $this->edit()->read($edit['bytes'], 'Plan', [XlsxCellRef::parse('A1'), XlsxCellRef::parse('B1'), XlsxCellRef::parse('C1'), XlsxCellRef::parse('B3'), XlsxCellRef::parse('E2')]);
		self::assertSame(array_combine(array_column($edit['cells'], 'cell'), array_column($edit['cells'], 'after')), $read);
		$package = $this->packages()->open($edit['bytes']);
		try {
			self::assertStringContainsString("Novo <&> \"x\"\t12.5\tFALSE", XlsxText::extract($package)['text']);
		} finally {
			$package->close();
		}
	}

	public function testANewCellTakesTheStyleOfItsRowOrColumnAndCalcPrIsCreatedInSchemaOrder(): void {
		$sheet = ['body' => '<cols><col min="4" max="6" width="9" style="2" customWidth="1"/></cols><sheetData>'
			. '<row r="2" s="1" customFormat="1"><c r="A2"><v>1</v></c></row><row r="8"/></sheetData>'];
		$parts = XlsxEditFixture::parts(['Plan' => $sheet], [], [], '');
		$bytes = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['B2' => 'x', 'E5' => 3, 'A4' => 2, 'A1' => true]), true)['bytes'];
		$after = $this->parts($bytes);
		self::assertStringContainsString('<row r="1"><c r="A1" t="b"><v>1</v></c></row><row r="2" s="1" customFormat="1"><c r="A2"><v>1</v></c><c r="B2" s="1" t="inlineStr">', $after['xl/worksheets/sheet1.xml']);
		self::assertStringContainsString('<row r="4"><c r="A4"><v>2</v></c></row><row r="5"><c r="E5" s="2"><v>3</v></c></row><row r="8"/>', $after['xl/worksheets/sheet1.xml']);
		self::assertStringContainsString('</definedNames><calcPr fullCalcOnLoad="1"/><extLst/>', $after['xl/workbook.xml']);
		self::assertStringNotContainsString('<dimension', $after['xl/worksheets/sheet1.xml']);
	}

	public function testTextIsNeutralizedAndTheMergeAnchorAndTableDataCellsAreWritable(): void {
		$table = '<?xml version="1.0"?><table ' . XlsxEditFixture::NS . ' id="1" name="T" ref="A5:B8" totalsRowCount="1"><tableColumns count="2"/></table>';
		$sheet = XlsxEditFixture::sheet('<row r="5"><c r="A5" t="inlineStr"><is><t>Col</t></is></c></row>', '', '<mergeCells count="1"><mergeCell ref="D1:E2"/></mergeCells><tableParts count="1"><tablePart r:id="rT"/></tableParts>');
		$sheet['rels'] = [['rT', 'table', '../tables/table1.xml']];
		$bytes = XlsxEditFixture::xlsx(['Plan' => $sheet], [], ['xl/tables/table1.xml' => $table]);
		$edit = $this->edit()->apply($bytes, 'Plan', $this->cells(['D1' => "a\u{202E}b\x01c\r\nd", 'A6' => 'data', 'B7' => 2]), true);
		self::assertSame("abc\nd", $edit['cells'][0]['after']['value']);
		self::assertStringContainsString("<t xml:space=\"preserve\">abc\nd</t>", $this->parts($edit['bytes'])['xl/worksheets/sheet1.xml']);
	}

	/** @return iterable<string,array{0:array<string,mixed>,1:array<string,mixed>,2:string}> sheets, cells and the refusal (the first sheet is the one written) */
	public static function refusals(): iterable {
		$tabled = XlsxEditFixture::sheet('', '', '<tableParts count="1"><tablePart r:id="rT"/></tableParts>') + ['rels' => [['rT', 'table', '../tables/table1.xml']]];
		$pivot = XlsxEditFixture::sheet('') + ['rels' => [['rP', 'pivotTable', '../pivotTables/pivotTable1.xml']]];
		yield 'formula' => [['Plan' => XlsxEditFixture::sheet(self::DATA)], ['C3' => 1], 'Cell C3 holds a formula'];
		yield 'shared formula' => [['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="A1"><f t="shared" si="0"/><v>1</v></c></row>')], ['A1' => 1], 'Cell A1 holds a formula'];
		yield 'array formula range' => [['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="A1"><f t="array" ref="A1:A3">B1:B3</f><v>1</v></c></row><row r="2"><c r="A2"><v>2</v></c></row>')], ['A2' => 1], 'Cell A2 holds a formula'];
		yield 'merged, not the anchor' => [['Plan' => XlsxEditFixture::sheet('', '', '<mergeCells count="1"><mergeCell ref="B2:C3"/></mergeCells>')], ['C3' => 'x'], 'Cell C3 is inside a merged range'];
		yield 'table header' => [['Plan' => $tabled], ['B1' => 'x'], 'Cell B1 is a header or totals cell'];
		yield 'table totals' => [['Plan' => $tabled], ['C5' => 1], 'Cell C5 is a header or totals cell'];
		yield 'protected sheet' => [['Plan' => XlsxEditFixture::sheet('', '', '<sheetProtection sheet="1" objects="1"/>')], ['A1' => 1], 'Sheet Plan is protected'];
		yield 'pivot table' => [['Plan' => $pivot], ['Z9' => 1], 'Sheet Plan holds a pivot table'];
		yield 'chart sheet' => [['Grafico' => ['body' => '<sheetViews/>', 'type' => 'chartsheet']], ['A1' => 1], 'Sheet Grafico is a chart or dialog sheet'];
		yield 'no such sheet' => [['Plan' => XlsxEditFixture::sheet('')], ['A1' => 1], 'The workbook has no worksheet with that name.'];
		yield 'rich value' => [['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="A1" vm="1"><v>0</v></c></row>')], ['A1' => 1], 'Cell A1 holds a rich value'];
		yield 'row without reference' => [['Plan' => XlsxEditFixture::sheet('<row><c r="A1"><v>0</v></c></row>')], ['A1' => 1], 'layout this tool does not edit'];
		yield 'cells out of order' => [['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="B1"><v>0</v></c><c r="A1"><v>0</v></c></row>')], ['A1' => 1], 'layout this tool does not edit'];
		yield 'one bad cell refuses all' => [['Plan' => XlsxEditFixture::sheet(self::DATA)], ['A1' => 'ok', 'C3' => 1], 'Cell C3 holds a formula'];
	}

	/**
	 * @param array<string,array<string,mixed>> $sheets the workbook
	 * @param array<string,mixed> $cells what is written
	 * @param string $message part of the refusal
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
	public function testRefusedBeforeAnythingIsBuilt(array $sheets, array $cells, string $message): void {
		$table = '<?xml version="1.0"?><table ' . XlsxEditFixture::NS . ' id="1" name="T" ref="A1:C5" totalsRowCount="1"><tableColumns count="3"/></table>';
		$pivot = '<?xml version="1.0"?><pivotTableDefinition ' . XlsxEditFixture::NS . ' name="P"/>';
		$bytes = XlsxEditFixture::xlsx($sheets, [], ['xl/tables/table1.xml' => $table, 'xl/pivotTables/pivotTable1.xml' => $pivot]);
		try {
			// The sheet asked for is the first one, except where the refusal is that no sheet has the name.
			$name = str_starts_with($message, 'The workbook has no worksheet') ? 'Outra' : (string)array_key_first($sheets);
			$this->edit()->apply($bytes, $name, $this->cells($cells), true);
			self::fail('written');
		} catch (ToolFailure $failure) {
			self::assertStringContainsString($message, $failure->getMessage());
		}
	}

	/** @return iterable<string,array{0:string,1:string}> workbooks refused whole */
	public static function refusedWorkbooks(): iterable {
		$plain = XlsxEditFixture::parts(['Plan' => XlsxEditFixture::sheet('')]);
		yield 'encrypted' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504), 'encrypted or protected by a password'];
		yield 'signed' => [OoxmlFixture::zip($plain + ['_xmlsignatures/sig1.xml' => '<Signature/>']), 'digitally signed'];
		yield 'shared workbook' => [OoxmlFixture::zip($plain + ['xl/revisions/revisionHeaders.xml' => '<headers/>']), 'legacy shared workbook'];
		yield 'not a zip' => ['plain text', 'structure this tool does not edit'];
		yield 'strict namespace' => [OoxmlFixture::zip(['xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://purl.oclc.org/ooxml/spreadsheetml/main"/>'] + $plain), 'saved as Strict Open XML'];
		yield 'markup compatibility in a relationship part the editor never follows' => [OoxmlFixture::zip($plain + ['docProps/_rels/app.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:x="urn:x" mc:Ignorable="x"/>']), 'structure this tool does not edit'];
		yield 'shared string index the table does not hold' => [OoxmlFixture::zip(['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData><row r="1"><c r="A1" t="s"><v>7</v></c></row></sheetData></worksheet>'] + $plain), 'structure this tool does not edit'];
		yield 'shared string only in a foreign namespace' => [OoxmlFixture::zip(['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>',
			'xl/sharedStrings.xml' => '<sst ' . XlsxEditFixture::NS . ' xmlns:o="urn:other"><o:si><o:t>foreign</o:t></o:si></sst>'] + $plain), 'structure this tool does not edit'];
		yield 'shared strings whose root is not SpreadsheetML' => [OoxmlFixture::zip(['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>',
			'xl/sharedStrings.xml' => '<sst xmlns="urn:other"><si><t>foreign</t></si></sst>'] + $plain), 'structure this tool does not edit'];
		yield 'workbook file past its ceiling' => [str_repeat('x', XlsxWorkbookEdit::MAX_PACKAGE_BYTES + 1), sprintf('larger than %d MiB', intdiv(XlsxWorkbookEdit::MAX_PACKAGE_BYTES, 1024 * 1024))];
		yield 'shared string cell without an index' => [OoxmlFixture::zip(['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData><row r="1"><c r="A1" t="s"/></row></sheetData></worksheet>'] + $plain), 'structure this tool does not edit'];
		yield 'sheet too large' => [OoxmlFixture::zip(['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData/>' . '<!--' . bin2hex(random_bytes(5300000)) . '-->' . '</worksheet>'] + $plain), 'too large to edit on the server'];
	}

	public function testTheSheetRelationshipMustNameAWorksheetByItsWholeTypeAndContentType(): void {
		$parts = XlsxEditFixture::parts(['Plan' => XlsxEditFixture::sheet('')]);
		$foreign = $parts;
		$foreign['xl/_rels/workbook.xml.rels'] = str_replace(OoxmlFixture::REL . '/worksheet', 'urn:example:worksheet', $parts['xl/_rels/workbook.xml.rels']);
		$untyped = $parts;
		$untyped['[Content_Types].xml'] = str_replace(XlsxEditFixture::TYPE . 'worksheet+xml', 'application/xml', $parts['[Content_Types].xml']);
		$strict = $parts;
		$strict['xl/_rels/workbook.xml.rels'] = str_replace(OoxmlFixture::REL . '/worksheet', 'http://purl.oclc.org/ooxml/officeDocument/relationships/worksheet', $parts['xl/_rels/workbook.xml.rels']);
		foreach (['foreign type with the same suffix' => $foreign, 'worksheet without its content type' => $untyped] as $case => $bad) {
			try {
				$this->edit()->apply(OoxmlFixture::zip($bad), 'Plan', $this->cells(['A1' => 1]), false);
				self::fail('accepted: ' . $case);
			} catch (ToolFailure $failure) {
				self::assertStringContainsString('structure this tool does not edit', $failure->getMessage(), $case);
			}
		}
		self::assertSame('Plan', $this->edit()->apply(OoxmlFixture::zip($strict), 'Plan', $this->cells(['A1' => 1]), false)['sheet'], 'the Strict type URI names a worksheet too');
	}

	/** @param string $bytes the workbook @param string $message part of the refusal */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedWorkbooks')]
	public function testRefusedWorkbooks(string $bytes, string $message): void {
		try {
			$this->edit()->apply($bytes, 'Plan', $this->cells(['A1' => 1]), true);
			self::fail('written');
		} catch (ToolFailure $failure) {
			self::assertStringContainsString($message, $failure->getMessage());
		}
	}

	public function testXstringEscapesAreWrittenForLiteralsAndDecodedWhenRead(): void {
		// Stored before the edit: an escaped A, an escaped literal, adjacent escapes, a surrogate pair, a shared string.
		$data = '<row r="1"><c r="A1" t="inlineStr"><is><t>_x0041_</t></is></c><c r="B1" t="inlineStr"><is><t>_x005F_x0041_</t></is></c>'
			. '<c r="C1" t="inlineStr"><is><t>_x0041__x0042_</t></is></c><c r="D1" t="inlineStr"><is><t>a_xD83D__xDE00_b</t></is></c>'
			. '<c r="E1" t="s"><v>0</v></c></row>';
		$bytes = XlsxEditFixture::xlsx(['Plan' => XlsxEditFixture::sheet($data)], ['x_x0031_y']);
		$literals = ['A1' => '_x0041_', 'B1' => '_x005F_x0041_', 'C1' => '_x0041__x0042_', 'D1' => 'plain_x12_ and _X0041_', 'E1' => '__x0041__'];
		$edit = $this->edit()->apply($bytes, 'Plan', $this->cells($literals), true);
		self::assertSame(['A', '_x0041_', 'AB', "a\u{1F600}b", 'x1y'], array_map(static fn (array $cell): string => $cell['before']['value'], $edit['cells']));
		$sheet = $this->parts($edit['bytes'])['xl/worksheets/sheet1.xml'];
		// The closing underscore of one escape can open the next one; only a lower-case x starts an escape.
		foreach (['_x005F_x0041_', '_x005F_x005F_x005F_x0041_', '_x005F_x0041__x005F_x0042_', 'plain_x12_ and _X0041_', '__x005F_x0041__'] as $stored) {
			self::assertStringContainsString('<t xml:space="preserve">' . $stored . '</t>', $sheet);
		}
		$read = $this->edit()->read($edit['bytes'], 'Plan', array_map(static fn (string $ref): XlsxCellRef => XlsxCellRef::parse($ref), array_keys($literals)));
		self::assertSame($literals, array_map(static fn (array $cell): string => $cell['value'], $read), 'every literal reads back as written');
	}

	public function testAnEditThatWouldPassTheSheetCeilingIsRefusedInThePlanAndTheWrite(): void {
		// Just under the byte ceiling, in text that does not compress past the package ratio.
		$data = '';
		for ($r = 1; strlen($data) < XlsxSheetSize::MAX_BYTES - 40000; $r++) {
			$data .= '<row r="' . $r . '"><c r="A' . $r . '" t="inlineStr"><is><t>' . bin2hex(random_bytes(16000)) . '</t></is></c></row>';
		}
		$bytes = XlsxEditFixture::xlsx(['Plan' => ['body' => '<sheetData>' . $data . '</sheetData>']]);
		$cells = $this->cells(array_fill_keys(array_map(static fn (int $r): string => 'B' . $r, range(1, 10)), str_repeat('x', 32767)));
		foreach ([false, true] as $rewrite) {
			try {
				$this->edit()->apply($bytes, 'Plan', $cells, $rewrite);
				self::fail('an edit past the sheet ceiling was ' . ($rewrite ? 'built' : 'planned'));
			} catch (ToolFailure $failure) {
				self::assertStringContainsString('would become too large to edit on the server', $failure->getMessage());
			}
		}
		self::assertSame('Plan', $this->edit()->apply($bytes, 'Plan', $this->cells(['B1' => 'small']), true)['sheet'], 'a small edit still fits');
	}

	public function testAnEditThatWouldPassTheRowCeilingIsRefusedInThePlanAndTheWrite(): void {
		// Review r2: A50001 on a sheet of 50000 rows was planned and written, then the receipt refused the sheet.
		$data = implode('', array_map(static fn (int $r): string => '<row r="' . $r . '"/>', range(1, XlsxSheetSize::MAX_ROWS)));
		$bytes = XlsxEditFixture::xlsx(['Plan' => XlsxEditFixture::sheet($data)]);
		foreach ([false, true] as $rewrite) {
			try {
				$this->edit()->apply($bytes, 'Plan', $this->cells(['A' . (XlsxSheetSize::MAX_ROWS + 1) => 'x']), $rewrite);
				self::fail('a row past the ceiling was ' . ($rewrite ? 'built' : 'planned'));
			} catch (ToolFailure $failure) {
				self::assertStringContainsString('would become too large to edit on the server', $failure->getMessage());
			}
		}
		self::assertSame('Plan', $this->edit()->apply($bytes, 'Plan', $this->cells(['A' . XlsxSheetSize::MAX_ROWS => 'x']), true)['sheet'], 'the last row stays editable');
	}

	public function testAnEscapeSplitAcrossRichTextRunsStaysLiteral(): void {
		// Review of bfa98729e: each run decodes on its own, so _x00 + 41_ is the literal text LibreOffice shows, not "A".
		$runs = '<r><t>_x00</t></r><r><rPr><b/></rPr><t>41_</t></r>';
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is>' . $runs . '</is></c>'
			. '<c r="C1" t="inlineStr"><is><r><t>_x0041_</t></r><r><t>b</t></r></is></c></row>');
		$parts = XlsxEditFixture::parts(['Plan' => $sheet]);
		$parts['xl/sharedStrings.xml'] = '<sst ' . XlsxEditFixture::NS . '><si>' . $runs . '</si></sst>';
		$edit = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['A1' => 'x', 'B1' => 'y', 'C1' => 'z']), false);
		self::assertSame(['_x0041_', '_x0041_', 'Ab'], array_map(static fn (array $cell): string => $cell['before']['value'], $edit['cells']),
			'shared string and inline string alike; an escape whole inside one run still decodes');
	}

	public function testASurrogatePairSplitAcrossRunsIsOneCharacterAndALoneHalfIsReplaced(): void {
		// Review of 9d0a23b22: runs decode on their own but join as UTF-16 units.
		$split = '<r><t>a_xD83D_</t></r><r><t>_xDE00_b</t></r>';
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is>' . $split . '</is></c>'
			. '<c r="C1" t="inlineStr"><is><r><t>_xD83D__xDE00_</t></r></is></c><c r="D1" t="inlineStr"><is><r><t>x_xD83D_</t></r><r><t>y</t></r></is></c>'
			. '<c r="E1" t="s"><v>1</v></c></row>');
		$parts = XlsxEditFixture::parts(['Plan' => $sheet]);
		$parts['xl/sharedStrings.xml'] = '<sst ' . XlsxEditFixture::NS . '><si>' . $split . '</si><si><r><t>_x00</t></r><r><t>41_</t></r></si></sst>';
		$edit = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['A1' => 1, 'B1' => 2, 'C1' => 3, 'D1' => 4, 'E1' => 5]), false);
		self::assertSame(["a\u{1F600}b", "a\u{1F600}b", "\u{1F600}", "x\u{FFFD}y", '_x0041_'], array_map(static fn (array $cell): string => $cell['before']['value'], $edit['cells']),
			'pair split across runs (shared and inline), pair in one run, lone half, escape cut in the middle');
	}

	public function testForeignTextInsideASharedStringIsNotItsText(): void {
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c></row>');
		$parts = XlsxEditFixture::parts(['Plan' => $sheet]);
		$parts['xl/sharedStrings.xml'] = '<sst ' . XlsxEditFixture::NS . ' xmlns:o="urn:other"><si><t>real</t><o:t>foreign</o:t><o:si><t>x</t></o:si></si></sst>';
		$edit = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['A1' => 'new']), false);
		self::assertSame(XlsxCellShown::of('text', 'realx'), $edit['cells'][0]['before'], 'only SpreadsheetML t counts, wherever it sits inside the si');
	}

	public function testAMacroEnabledWorkbookIsEditedWithItsVbaProjectKeptByteForByte(): void {
		$parts = XlsxEditFixture::parts(['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="A1"><v>1</v></c></row>')]);
		$parts['[Content_Types].xml'] = str_replace(\OCA\Mcp\Modules\Files\Office\OfficeDocumentText::XLSX . '.main+xml', 'application/vnd.ms-excel.sheet.macroEnabled.main+xml',
			str_replace('</Types>', '<Default Extension="bin" ContentType="application/vnd.ms-office.vbaProject"/></Types>', $parts['[Content_Types].xml']));
		$parts['xl/_rels/workbook.xml.rels'] = str_replace('</Relationships>', '<Relationship Id="rIdV" Type="http://schemas.microsoft.com/office/2006/relationships/vbaProject" Target="vbaProject.bin"/></Relationships>', $parts['xl/_rels/workbook.xml.rels']);
		$parts['xl/vbaProject.bin'] = "\xD0\xCF\x11\xE0vba-project-" . str_repeat("\x00\x7F", 64);
		$edit = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['A1' => 2]), true);
		self::assertTrue($edit['macros'], 'the plan warns that the macros are kept');
		$after = $this->parts($edit['bytes']);
		self::assertSame($parts['xl/vbaProject.bin'], $after['xl/vbaProject.bin']);
		self::assertSame($parts['[Content_Types].xml'], $after['[Content_Types].xml'], 'still a macro-enabled workbook');
		self::assertSame($parts['xl/_rels/workbook.xml.rels'], $after['xl/_rels/workbook.xml.rels']);
	}

	public function testMacrosAreReportedAndKept(): void {
		$parts = XlsxEditFixture::parts(['Plan' => XlsxEditFixture::sheet('')]) + ['xl/vbaProject.bin' => "\x01\x02macro"];
		$edit = $this->edit()->apply(OoxmlFixture::zip($parts), 'Plan', $this->cells(['A1' => 1]), true);
		self::assertTrue($edit['macros']);
		self::assertSame("\x01\x02macro", $this->parts($edit['bytes'])['xl/vbaProject.bin']);
	}

	/** @param array<string,mixed> $cells A1 => value @return list<array{0:XlsxCellRef,1:\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellValue}> */
	private function cells(array $cells): array {
		return XlsxCellInput::parse($cells);
	}

	/** @param string $bytes a package @return array<string,string> its parts by name, in archive order */
	private function parts(string $bytes): array {
		$package = $this->packages()->open($bytes);
		try {
			$out = [];
			foreach ($package->entries() as $entry) {
				$out[$entry['name']] = $package->part($entry['name']);
			}
			return $out;
		} finally {
			$package->close();
		}
	}

	/** @return XlsxWorkbookEdit the edit over real packages */
	private function edit(): XlsxWorkbookEdit {
		return new XlsxWorkbookEdit($this->packages());
	}

	/** @return OfficePackages packages over the system temporary directory */
	private function packages(): OfficePackages {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsx'));
		return new OfficePackages($temp);
	}
}
