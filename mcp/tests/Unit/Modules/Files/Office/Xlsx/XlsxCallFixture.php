<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellInput;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxEditBudget;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxPartBudget;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use XMLReader;

/**
 * Workbooks for the whole-call memory test, built in a process of their own ({@see self::write()}) so the call measured
 * starts from a file, as it does in Files. A shape sweeps one axis of {@see XlsxEditBudget}: rows (dense with attributes,
 * empty, or long inline text), merged ranges, shared strings, media that does or does not compress, the workbook, table
 * and relationship parts at their ceilings (with tables, that many tables each at its own), and the cells of the call.
 * With fill, rows are added until the cost of the call is just under the budget, the ceilings of the sheet alone kept.
 */
final class XlsxCallFixture {
	/** Static builders only. */
	private function __construct() {
	}

	/**
	 * @param int $count cells of the call
	 * @param int $bytes bytes of text of each value
	 * @param string $column the column they are written to, rows 1 to count
	 * @return array<string,string> the cells, their text hard to compress so no ratio refuses the sheet written
	 */
	public static function cells(int $count, int $bytes, string $column): array {
		$cells = [];
		for ($row = 1; $row <= $count; $row++) {
			$text = '';
			for ($i = 0; strlen($text) < $bytes; $i++) {
				$text .= hash('sha256', $row . ':' . $i);
			}
			$cells[$column . $row] = substr($text, 0, $bytes);
		}
		return $cells;
	}

	/**
	 * @param string $path where to write the workbook
	 * @param array{rows?:int,row?:string,merges?:int,shared?:int,media?:int,compressible?:bool,parts?:bool,tables?:int,fill?:bool,count?:int,bytes?:int,column?:string} $shape
	 *        the shape; count, bytes and column describe the call, for fill
	 * @return array{package:int,sheet:int,nodes:int,cost:int} what was written and the cost of the call over it
	 */
	public static function write(string $path, array $shape): array {
		$cells = XlsxCellInput::parse(self::cells($shape['count'] ?? 1, $shape['bytes'] ?? 1, $shape['column'] ?? 'C'));
		$shared = static fn (string $bytes): int => ($shape['shared'] ?? 0) > 0 ? self::sharedBytes($bytes) : 0;
		// What the cells add to the sheet written, which the budget weighs again.
		$added = ($shape['count'] ?? 1) * (($shape['bytes'] ?? 1) + 96);
		$fits = static function (array $built, int $rows) use ($cells, $shared, $added, $shape): bool {
			$budget = XlsxEditBudget::of(strlen($built[0]), $cells)->withWorkbook($built[3], $built[4]);
			$room = XlsxEditBudget::MAX_COST - 262144;
			// The ceilings of the sheet alone stay in force, with room for the cells the call adds.
			return $rows <= XlsxSheetSize::MAX_ROWS - XlsxCellInput::MAX_CELLS && $built[2] <= XlsxSheetSize::MAX_NODES - 4000 && strlen($built[1]) + $added <= XlsxSheetSize::MAX_BYTES
				&& $budget->cost(strlen($built[1]), $built[2], $shared($built[0])) <= $room
				&& $budget->cost(strlen($built[1]) + $added, $built[2] + 8 * ($shape['count'] ?? 1), 0) <= $room;
		};
		$rows = $shape['rows'] ?? 1;
		$built = self::build($shape, $rows);
		if (($shape['fill'] ?? false) === true) {
			// Bisected to 64 rows: the most rows whose call still fits the budget.
			[$low, $high] = [1, $rows];
			while ($fits(self::build($shape, $high), $high)) {
				[$low, $high] = [$high, $high * 2];
			}
			while ($high - $low > 64) {
				$middle = intdiv($low + $high, 2);
				$fits(self::build($shape, $middle), $middle) ? $low = $middle : $high = $middle;
			}
			$built = self::build($shape, $low);
		}
		[$bytes, $sheet, $nodes, $workbookBytes, $workbookNodes] = $built;
		file_put_contents($path, $bytes);
		$cost = XlsxEditBudget::of(strlen($bytes), $cells)->withWorkbook($workbookBytes, $workbookNodes)->cost(strlen($sheet), $nodes, $shared($bytes));
		return ['package' => strlen($bytes), 'sheet' => strlen($sheet), 'nodes' => $nodes, 'cost' => $cost];
	}

	/**
	 * @param array<string,mixed> $shape as {@see self::write()}
	 * @param int $rows rows of the worksheet
	 * @return array{0:string,1:string,2:int,3:int,4:int} the package, its worksheet, the nodes of that worksheet, and the
	 *         bytes and nodes of the workbook part
	 */
	private static function build(array $shape, int $rows): array {
		$data = '<row r="1"><c r="A1" t="s"><v>0</v></c></row>';
		for ($r = 2; $r <= $rows; $r++) {
			$data .= match ($shape['row'] ?? 'dense') {
				'empty' => '<row r="' . $r . '"/>',
				'text' => '<row r="' . $r . '"><c r="A' . $r . '" t="inlineStr"><is><t>' . self::cells(1, 4096, 'A')['A1'] . $r . '</t></is></c></row>',
				default => '<row r="' . $r . '" s="1" customFormat="1" customHeight="1" ht="15"><c r="A' . $r . '" s="1" t="s"><v>' . ($r % 50) . '</v></c><c r="B' . $r . '" s="1" t="n"><v>1</v></c></row>',
			};
		}
		$merges = '';
		for ($i = 1; $i <= ($shape['merges'] ?? 0); $i++) {
			$merges .= '<mergeCell ref="D' . $i . ':E' . $i . '"/>';
		}
		$sheet = XlsxEditFixture::sheet($data, '<dimension ref="A1:E2"/>', $merges === '' ? '' : '<mergeCells>' . $merges . '</mergeCells>');
		$parts = ($shape['parts'] ?? false) === true;
		$tables = $parts ? max(1, $shape['tables'] ?? 1) : 0;
		if ($parts) {
			$sheet['rels'] = array_map(static fn (int $i): array => ['t' . $i, 'table', '../tables/t' . $i . '.xml'], range(1, $tables));
		}
		$strings = ($shape['shared'] ?? 0) > 0
			? array_map(static fn (int $i): string => self::cells(1, 16000, 'A')['A1'] . $i, range(1, max(50, intdiv($shape['shared'], 16100))))
			: array_fill(0, 50, 'x');
		$all = XlsxEditFixture::parts(['Plan' => $sheet], $strings);
		if ($parts) {
			// The workbook at its node ceiling: elements near theirs, each carrying attributes.
			$all['xl/workbook.xml'] = str_replace('<extLst/>', '<extLst>' . str_repeat('<ext uri="x" a="1" b="2" c="3"/>', intdiv(XlsxPartBudget::MAX_NODES, 5) - 200) . '</extLst>', $all['xl/workbook.xml']);
			// Every table at its own ceilings, columns with attributes.
			$columns = min(XlsxPartBudget::MAX_ELEMENTS, OfficeLimits::MAX_COLUMNS, intdiv(XlsxPartBudget::MAX_NODES, 4)) - 100;
			for ($i = 1; $i <= $tables; $i++) {
				$all['xl/tables/t' . $i . '.xml'] = '<table ' . XlsxEditFixture::NS . ' ref="H' . (2 * $i) . ':I' . (2 * $i + 1) . '"><tableColumns>' . str_repeat('<tableColumn id="1" name="x" dataDxfId="0"/>', $columns) . '</tableColumns></table>';
			}
			$all['xl/worksheets/_rels/sheet1.xml.rels'] = str_replace('</Relationships>', str_repeat('<Relationship Id="x" Type="x" Target="x" TargetMode="External"/>', OfficeLimits::MAX_RELATIONSHIPS - 100 - $tables) . '</Relationships>',
				OoxmlFixture::rels($sheet['rels']));
		}
		$stored = [];
		if (($shape['media'] ?? 0) > 0) {
			if (($shape['compressible'] ?? false) === true) {
				// Hex text deflates to a little over half its size: about the size asked for once stored.
				$all['xl/media/image1.bmp'] = self::cells(1, intdiv($shape['media'] * 9, 5), 'A')['A1'];
			} else {
				$all['docProps/thumbnail.png'] = "\x89PNG\r\n\x1a\n" . random_bytes($shape['media']);
				$stored = ['docProps/thumbnail.png' => 1];
			}
		}
		$xml = $all['xl/worksheets/sheet1.xml'];
		return [OoxmlFixture::zip($all, $stored), $xml, self::nodes($xml), strlen($all['xl/workbook.xml']), self::nodes($all['xl/workbook.xml'])];
	}

	/** @param string $xml a worksheet @return int its nodes, as {@see \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize} counts them */
	private static function nodes(string $xml): int {
		$reader = new XMLReader();
		$reader->XML($xml);
		$nodes = 0;
		while ($reader->read()) {
			if ($reader->nodeType !== XMLReader::END_ELEMENT) {
				$nodes += 1 + ($reader->nodeType === XMLReader::ELEMENT ? $reader->attributeCount : 0);
			}
		}
		return $nodes;
	}

	/** @param string $bytes a package @return int the inflated size of its shared strings part */
	private static function sharedBytes(string $bytes): int {
		$path = (string)tempnam(sys_get_temp_dir(), 'xlsxfix');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$size = (int)($zip->statName('xl/sharedStrings.xml')['size'] ?? 0);
		$zip->close();
		unlink($path);
		return $size;
	}
}
