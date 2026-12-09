<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellReading;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxRefusal;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;
use PHPUnit\Framework\TestCase;

/**
 * The cost of the tree an edit builds is bounded before it is built: libxml memory sits outside memory_limit, so the
 * worst sheet within the ceilings is edited in a child process and its real resident set size is measured.
 */
final class XlsxSheetSizeTest extends TestCase {
	/** Resident set size an edit may take with every part at its ceiling: the target (128 MiB) plus a margin for the platform. */
	private const RSS_BUDGET = 144 * 1024 * 1024;
	/** Peak resident set size of the whole process (PHP, the workbook read from its file, the edit) under memory_limit 128M. */
	private const PROCESS_BUDGET = 120 * 1024 * 1024;

	/** @return iterable<string,array{0:string,1:bool}> worksheet data and whether it is within the ceilings */
	public static function sheets(): iterable {
		$rows = static fn (int $count, int $from = 1): string => implode('', array_map(static fn (int $r): string => '<row r="' . $r . '"><c r="A' . $r . '"><v>' . $r . '</v></c></row>', range($from, $from + $count - 1)));
		yield 'rows at the ceiling' => [$rows(XlsxSheetSize::MAX_ROWS), true];
		yield 'one row too many' => [$rows(XlsxSheetSize::MAX_ROWS + 1), false];
		yield 'one cell too many' => ['<row r="1">' . implode('', array_map(static fn (int $c): string => '<c r="' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellRef::letters($c % 16384 + 1) . '1"/>', range(1, XlsxSheetSize::MAX_CELLS + 1))) . '</row>', false];
		yield 'one element too many' => ['<row r="1"><c r="A1" t="inlineStr"><is>' . str_repeat('<r><t>a</t></r>', intdiv(XlsxSheetSize::MAX_ELEMENTS, 2)) . '</is></c></row>', false];
	}

	/** @param string $data sheetData children @param bool $within whether the sheet is editable */
	#[\PHPUnit\Framework\Attributes\DataProvider('sheets')]
	public function testRowsCellsAndElementsAreCountedBeforeTheTree(string $data, bool $within): void {
		$xml = '<?xml version="1.0"?><worksheet ' . XlsxEditFixture::NS . '><sheetData>' . $data . '</sheetData></worksheet>';
		try {
			XlsxSheetSize::assertEditable($xml, 'Plan');
			self::assertTrue($within, 'accepted past a ceiling');
		} catch (XlsxRefusal $refusal) {
			self::assertFalse($within, 'refused within the ceilings');
			self::assertSame(XlsxRefusal::SHEET_TOO_LARGE, $refusal->reason);
		}
	}

	public function testBytesAreCheckedBeforeAndAfterTheEdit(): void {
		$sheet = static fn (int $bytes): string => str_pad('<worksheet ' . XlsxEditFixture::NS . '><sheetData/><!--', $bytes - 15, 'x') . '--></worksheet>';
		XlsxSheetSize::assertEditable($sheet(XlsxSheetSize::MAX_BYTES), 'Plan');
		XlsxSheetSize::assertResult($sheet(XlsxSheetSize::MAX_BYTES), 'Plan');
		foreach ([[XlsxSheetSize::assertEditable(...), XlsxRefusal::SHEET_TOO_LARGE], [XlsxSheetSize::assertResult(...), XlsxRefusal::RESULT_TOO_LARGE]] as [$check, $reason]) {
			try {
				$check($sheet(XlsxSheetSize::MAX_BYTES + 1), 'Plan');
				self::fail('accepted one byte past the ceiling');
			} catch (XlsxRefusal $refusal) {
				self::assertSame($reason, $refusal->reason);
			}
		}
	}

	/** @return iterable<string,array{0:string}> worksheet shapes that fill the node ceiling in different ways (review r3) */
	public static function worstShapes(): iterable {
		yield 'attributes on every row and cell' => ['attributes'];
		yield 'whitespace between rows' => ['whitespace'];
		yield 'processing instructions and comments at their ceiling, attributes after them' => ['markup'];
	}

	/** @param string $shape how the worksheet fills its ceilings */
	#[\PHPUnit\Framework\Attributes\DataProvider('worstShapes')]
	public function testTheWorstEditWithinTheCeilingsStaysWithinTheMemoryBudget(string $shape): void {
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, self::worstWorkbook($shape));
		try {
			[$used, $result, $peak] = $this->probe($path, ['A1' => 'x'], '128M');
		} finally {
			unlink($path);
		}
		self::assertSame('ok', $result, 'the worst edit within the ceilings is accepted');
		self::assertLessThan(self::RSS_BUDGET, $used, sprintf('edit took %.1f MiB of resident memory', $used / 1048576));
		self::assertLessThan(self::PROCESS_BUDGET, $peak, sprintf('the process peaked at %.1f MiB of resident memory', $peak / 1048576));
	}

	/** @return iterable<string,array{0:string}> worksheet data past the node ceiling, every kind of node */
	public static function nodeFloods(): iterable {
		$count = XlsxSheetSize::MAX_NODES + 1;
		yield 'processing instructions' => [str_repeat('<?a?>', $count)];
		yield 'comments' => [str_repeat('<!--c-->', $count)];
		yield 'whitespace' => ['<row r="1">' . str_repeat(' <c r="A1"/>', intdiv($count, 3) + 1) . '</row>'];
		yield 'attributes' => [implode('', array_map(static fn (int $r): string => '<row r="' . $r . '" s="1" customFormat="1" customHeight="1" ht="15" spans="1:1" x14ac:dyDescent="0.25" xmlns:x14ac="urn:x"/>', range(1, intdiv($count, 9) + 1)))];
	}

	/** @param string $data sheetData children past the node ceiling */
	#[\PHPUnit\Framework\Attributes\DataProvider('nodeFloods')]
	public function testEveryKindOfNodeCountsAgainstTheCeiling(string $data): void {
		$this->expectExceptionObject(new XlsxRefusal(XlsxRefusal::SHEET_TOO_LARGE, 'Plan'));
		XlsxSheetSize::assertEditable('<worksheet ' . XlsxEditFixture::NS . '><sheetData>' . $data . '</sheetData></worksheet>', 'Plan');
	}

	/** @return iterable<string,array{0:string}> worksheet data that libxml's streaming reader would keep whole (review of OF-1) */
	public static function markupFloods(): iterable {
		yield 'processing instructions' => [str_repeat('<?a b?>', 700000)];
		yield 'comments' => [str_repeat('<!--c-->', 600000)];
	}

	/** @param string $data sheetData children made of nodes the streaming reader keeps */
	#[\PHPUnit\Framework\Attributes\DataProvider('markupFloods')]
	public function testProcessingInstructionsAndCommentsAreRefusedOnTheBytes(string $data): void {
		$parts = XlsxEditFixture::parts(['Plan' => ['body' => '<sheetData><row r="1"><c r="A1"><v>1</v></c></row>' . $data . '</sheetData>']]);
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts, array_fill_keys(array_keys($parts), 1)));
		unset($parts);
		try {
			[$used, $result] = $this->probe($path, ['A1' => 'x']);
		} finally {
			unlink($path);
		}
		self::assertStringContainsString('too large to edit on the server', $result);
		self::assertLessThan(32 * 1024 * 1024, $used, sprintf('the refusal took %.1f MiB of resident memory', $used / 1048576));
	}

	/**
	 * @param string $shape how the worksheet fills the node ceiling
	 * @return string a workbook whose worksheet sits at its ceilings, with every other part the edit reads at its own:
	 *                shared strings just under their ceiling, workbook, table and relationships near theirs and the package's own
	 */
	private static function worstWorkbook(string $shape): string {
		// Compressed, as a real workbook is: stored, its XML alone would pass the package ceiling.
		return \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip(self::worstParts($shape));
	}

	/**
	 * @param string $shape how the worksheet fills the node ceiling
	 * @param int $room nodes left under the ceiling for the edit to add
	 * @return array<string,string> the parts of {@see self::worstWorkbook()}
	 */
	private static function worstParts(string $shape, int $room = 50): array {
		$budget = XlsxSheetSize::MAX_NODES - $room;
		$data = '<row r="1"><c r="A1" t="s"><v>1</v></c></row>';
		$nodes = 7;
		for ($r = 2;; $r++) {
			[$piece, $cost] = match ($shape) {
				'attributes' => ['<row r="' . $r . '" s="1" customFormat="1" customHeight="1" ht="15"><c r="A' . $r . '" s="1" t="s"><v>' . ($r % 500) . '</v></c><c r="B' . $r . '" s="1" t="n"><v>1</v></c></row>', 18],
				'whitespace' => ['<row r="' . $r . '"> </row> ', 4],
				default => [$r <= 11 ? str_repeat('<?a?><!--c-->', 45) : '<row r="' . $r . '" s="1" customFormat="1" customHeight="1" ht="15"><c r="A' . $r . '" s="1" t="s"><v>' . ($r % 500) . '</v></c><c r="B' . $r . '" s="1" t="n"><v>1</v></c></row>', $r <= 11 ? 90 : 18],
			};
			if ($nodes + $cost > $budget || $r > XlsxSheetSize::MAX_ROWS - 1 || strlen($data) + strlen($piece) > XlsxSheetSize::MAX_BYTES - 4096) {
				break;
			}
			$data .= $piece;
			$nodes += $cost;
		}
		$sheet = ['body' => '<sheetData>' . $data . '</sheetData>', 'rels' => [['t', 'table', '../tables/t.xml']]];
		// Shared strings of 16 KB each, filling their own ceiling.
		$parts = XlsxEditFixture::parts(['Plan' => $sheet], array_map(static fn (): string => bin2hex(random_bytes(8000)), range(1, intdiv(XlsxCellReading::MAX_SHARED_PART_BYTES, 16100))));
		$parts['xl/workbook.xml'] = str_replace('<extLst/>', '<extLst>' . str_repeat('<ext uri="x"/>', XlsxPartBudget::MAX_ELEMENTS - 100) . '</extLst>', $parts['xl/workbook.xml']);
		$parts['xl/tables/t.xml'] = '<table ' . XlsxEditFixture::NS . ' ref="E1:F2"><tableColumns>' . str_repeat('<tableColumn id="1" name="x"/>', min(XlsxPartBudget::MAX_ELEMENTS, \OCA\Mcp\Modules\Files\Office\OfficeLimits::MAX_COLUMNS) - 100) . '</tableColumns></table>';
		$parts['xl/worksheets/_rels/sheet1.xml.rels'] = str_replace('</Relationships>', str_repeat('<Relationship Id="x" Type="x" Target="x" TargetMode="External"/>', \OCA\Mcp\Modules\Files\Office\OfficeLimits::MAX_RELATIONSHIPS - 100) . '</Relationships>',
			\OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::rels([['t', 'table', '../tables/t.xml']]));
		return $parts;
	}

	/**
	 * @param int $size the size the package must reach, at most
	 * @param bool $compressible whether the media compresses (hex text) or not (random bytes stored)
	 * @param int $room nodes left under the sheet ceiling for the edit to add
	 * @return string the worst workbook, its XML compressed, with media filling it to that size
	 */
	private static function packageWithMedia(int $size, bool $compressible = false, int $room = 50): string {
		$parts = self::worstParts('attributes', $room);
		$fill = $size - strlen(\OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts)) - 4096;
		if (!$compressible) {
			$parts['docProps/thumbnail.png'] = "\x89PNG\r\n\x1a\n" . random_bytes(max(0, $fill - 8));
			return \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts, ['docProps/thumbnail.png' => 1]);
		}
		// Hex text deflates to a little over half its size; grown until the package reaches the size asked for.
		$media = bin2hex(random_bytes(max(0, intdiv($fill, 2))));
		do {
			$parts['xl/media/image1.bmp'] = $media;
			$bytes = \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts);
			$media .= bin2hex(random_bytes(65536));
		} while (strlen($bytes) < $size - 262144);
		return $bytes;
	}

	/** @return iterable<string,array{0:bool}> media that does or does not compress */
	public static function media(): iterable {
		yield 'incompressible media' => [false];
		yield 'compressible media' => [true];
	}

	/** @param bool $compressible whether the media compresses */
	#[\PHPUnit\Framework\Attributes\DataProvider('media')]
	public function testTheLargestEditOfAPackageAtItsCeilingStaysUnder120MiB(bool $compressible): void {
		// Review of bfa98729e: 200 cells with the most text one call takes, on a sheet left just enough room for them.
		$bytes = self::packageWithMedia(XlsxWorkbookEdit::MAX_PACKAGE_BYTES - 200000, $compressible, 2000);
		self::assertLessThanOrEqual(XlsxWorkbookEdit::MAX_PACKAGE_BYTES, strlen($bytes));
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, $bytes);
		unset($bytes);
		$text = str_repeat('x', intdiv(\OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::MAX_BYTES, \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::MAX_CELLS) - 64);
		$cells = array_fill_keys(array_map(static fn (int $r): string => 'C' . $r, range(1, \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::MAX_CELLS)), $text);
		try {
			[$used, $result, $peak] = $this->probe($path, $cells, '128M');
		} finally {
			unlink($path);
		}
		self::assertSame('ok', $result, 'the largest edit of a package at its ceiling is accepted');
		self::assertLessThan(self::PROCESS_BUDGET, $peak, sprintf('the process peaked at %.1f MiB of resident memory', $peak / 1048576));
	}

	public function testAPackageAtItsCeilingWithMediaStaysWithinTheMemoryBudget(): void {
		// Review of c06e5ee57: the media of a package costs on the read and on the rewrite, beside the XML at its ceilings.
		$bytes = self::packageWithMedia(XlsxWorkbookEdit::MAX_PACKAGE_BYTES - 16384);
		self::assertLessThanOrEqual(XlsxWorkbookEdit::MAX_PACKAGE_BYTES, strlen($bytes));
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, $bytes);
		unset($bytes);
		try {
			[$used, $result, $peak] = $this->probe($path, ['A1' => 'x'], '128M');
		} finally {
			unlink($path);
		}
		self::assertSame('ok', $result, 'a package at its ceiling is accepted');
		self::assertLessThan(self::PROCESS_BUDGET, $peak, sprintf('the process peaked at %.1f MiB of resident memory', $peak / 1048576));
	}

	public function testAPackagePastItsCeilingIsRefusedBeforeItIsOpened(): void {
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, self::packageWithMedia(20 * 1024 * 1024 - 4096));
		try {
			[$used, $result, $peak] = $this->probe($path, ['A1' => 'x'], '128M');
		} finally {
			unlink($path);
		}
		self::assertStringContainsString(sprintf('larger than %d MiB', intdiv(XlsxWorkbookEdit::MAX_PACKAGE_BYTES, 1024 * 1024)), $result);
		self::assertLessThan(64 * 1024 * 1024, $peak, sprintf('the refusal peaked at %.1f MiB of resident memory', $peak / 1048576));
	}

	public function testSharedStringsPastTheirCeilingAreRefusedWhenAChangedCellHoldsOne(): void {
		$strings = array_map(static fn (): string => bin2hex(random_bytes(8192)), range(1, intdiv(XlsxCellReading::MAX_SHARED_PART_BYTES, 16384) + 2));
		$bytes = XlsxEditFixture::xlsx(['Plan' => XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1"><v>1</v></c></row>')], $strings);
		$temp = $this->createMock(\OCP\ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsx'));
		$edit = new \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit(new \OCA\Mcp\Modules\Files\Office\OfficePackages($temp));
		self::assertSame('Plan', $edit->apply($bytes, 'Plan', \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::parse(['B1' => 2]), false)['sheet'], 'a cell without a shared string does not read them');
		$this->expectExceptionMessage('part too large to edit on the server');
		$edit->apply($bytes, 'Plan', \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput::parse(['A1' => 'x']), false);
	}

	public function testASheetPastTheCeilingsIsRefusedBeforeTheTreeIsBuilt(): void {
		// 198 thousand rows fit in 10 MiB and took about 260 MiB of resident memory to edit before the ceilings existed.
		$data = implode('', array_map(static fn (int $r): string => '<row r="' . $r . '"><c r="A' . $r . '"><v>' . $r . '</v></c></row>', range(1, 198000)));
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, XlsxEditFixture::xlsx(['Plan' => ['body' => '<sheetData>' . $data . '</sheetData>']]));
		unset($data);
		try {
			[$used, $result] = $this->probe($path);
		} finally {
			unlink($path);
		}
		self::assertStringContainsString('too large to edit on the server', $result);
		self::assertLessThan(32 * 1024 * 1024, $used, sprintf('the refusal took %.1f MiB of resident memory', $used / 1048576));
	}

	/** @return iterable<string,array{0:\Closure(array<string,string>):array<string,string>}> parts besides the worksheet, built to exhaust memory (review r2) */
	public static function hugeParts(): iterable {
		yield 'workbook with a million extensions' => [static fn (array $parts): array => ['xl/workbook.xml' => str_replace('<extLst/>', '<extLst>' . str_repeat('<ext uri="x"/>', 1000000) . '</extLst>', $parts['xl/workbook.xml'])] + $parts];
		yield 'table with 600 thousand columns' => [static fn (array $parts): array => array_replace($parts, ['xl/tables/table1.xml' => '<table ' . XlsxEditFixture::NS . ' ref="A1:B2"><tableColumns>' . str_repeat('<tableColumn id="1" name="a"/>', 600000) . '</tableColumns></table>'])];
		yield 'shared string of 32 thousand runs' => [static fn (array $parts): array => ['xl/sharedStrings.xml' => '<sst ' . XlsxEditFixture::NS . '><si>' . str_repeat('<r><t>x</t></r>', 32000) . '</si></sst>'] + $parts];
		yield 'workbook of 100 thousand comments' => [static fn (array $parts): array => ['xl/workbook.xml' => str_replace('<extLst/>', str_repeat('<!--c-->', XlsxPartBudget::MAX_NODES + 1) . '<extLst/>', $parts['xl/workbook.xml'])] + $parts];
		yield 'shared string of 20 thousand processing instructions' => [static fn (array $parts): array => ['xl/sharedStrings.xml' => '<sst ' . XlsxEditFixture::NS . '><si><t>a</t>' . str_repeat('<?a?>', 20000) . '</si></sst>'] + $parts];
		yield 'worksheet relationships of 100 thousand entries' => [static fn (array $parts): array => array_replace($parts, ['xl/worksheets/_rels/sheet1.xml.rels' => \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::rels(array_merge([['rIdT', 'table', '../tables/table1.xml']], array_map(static fn (int $i): array => ['r' . $i, 'hyperlink', 'x' . $i . '.xml'], range(1, 100000))))])];
	}

	/** @param \Closure(array<string,string>):array<string,string> $grow adds the huge part */
	#[\PHPUnit\Framework\Attributes\DataProvider('hugeParts')]
	public function testAHugePartBesidesTheWorksheetIsRefusedBeforeItIsHeld(\Closure $grow): void {
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c></row>');
		$sheet['rels'] = [['rIdT', 'table', '../tables/table1.xml']];
		$parts = $grow(XlsxEditFixture::parts(['Plan' => $sheet], ['old']) + ['xl/tables/table1.xml' => '<table ' . XlsxEditFixture::NS . ' ref="C1:D2"/>']);
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		// Stored without compression, as the review built them, so no package ratio refuses them first.
		file_put_contents($path, \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts, array_fill_keys(array_keys($parts), 1)));
		unset($parts);
		$started = microtime(true);
		try {
			[$used, $result] = $this->probe($path, ['A1' => 'x']);
		} finally {
			unlink($path);
		}
		// A part stored past the package ceiling is refused by that ceiling first; a smaller one by the part budget.
		self::assertStringContainsString('too large to edit on the server', $result);
		self::assertLessThan(32 * 1024 * 1024, $used, sprintf('the refusal took %.1f MiB of resident memory', $used / 1048576));
		self::assertLessThan(10.0, microtime(true) - $started, 'the refusal is quick');
	}

	public function testAWorkbookAndTablesWithinTheirCeilingsAreEditedWithinTheBudget(): void {
		$count = intdiv(XlsxPartBudget::MAX_ELEMENTS, 2) - 50;
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c></row>');
		$sheet['rels'] = [['rIdT', 'table', '../tables/table1.xml']];
		$parts = XlsxEditFixture::parts(['Plan' => $sheet], ['old']);
		$parts['xl/workbook.xml'] = str_replace('<extLst/>', '<extLst>' . str_repeat('<ext uri="x"/>', $count) . '</extLst>', $parts['xl/workbook.xml']);
		$parts['xl/tables/table1.xml'] = '<table ' . XlsxEditFixture::NS . ' ref="C1:D2"><tableColumns>' . str_repeat('<tableColumn id="1" name="a"/>', $count) . '</tableColumns></table>';
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, \OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture::zip($parts));
		try {
			[$used, $result] = $this->probe($path, ['A1' => 'x']);
		} finally {
			unlink($path);
		}
		self::assertSame('ok', $result);
		self::assertLessThan(32 * 1024 * 1024, $used, sprintf('the edit took %.1f MiB of resident memory', $used / 1048576));
	}

	/**
	 * @param string $path the workbook
	 * @param array<string,mixed>|null $cells the cells to write, null for B2 and A1
	 * @param string $limit memory_limit of the child process
	 * @return array{0:int,1:string,2:int} resident bytes the edit took, its result and the peak of the whole process
	 */
	private function probe(string $path, ?array $cells = null, string $limit = '-1'): array {
		$output = [];
		exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . $limit . ' ' . escapeshellarg(__DIR__ . '/xlsx-rss-probe.php') . ' ' . escapeshellarg($path)
			. ($cells === null ? '' : ' ' . escapeshellarg((string)json_encode($cells))) . ' 2>&1', $output, $status);
		self::assertSame(0, $status, implode("\n", $output));
		[$used, $peak, $result] = explode(' ', (string)end($output), 3);
		return [(int)$used, $result, (int)$peak];
	}
}
