<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxRefusal;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSheetSize;
use PHPUnit\Framework\TestCase;

/**
 * The cost of the tree an edit builds is bounded before it is built: libxml memory sits outside memory_limit, so the
 * worst sheet within the ceilings is edited in a child process and its real resident set size is measured.
 */
final class XlsxSheetSizeTest extends TestCase {
	/** Resident set size an edit may take at the ceilings: the calibration target (128 MiB) plus a margin for the platform. */
	private const RSS_BUDGET = 160 * 1024 * 1024;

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

	public function testTheWorstSheetWithinTheCeilingsStaysWithinTheMemoryBudget(): void {
		$data = '';
		$per = intdiv(XlsxSheetSize::MAX_CELLS, XlsxSheetSize::MAX_ROWS);
		for ($r = 1; $r <= XlsxSheetSize::MAX_ROWS; $r++) {
			$data .= '<row r="' . $r . '">';
			for ($c = 1; $c <= $per; $c++) {
				$data .= '<c r="' . \OCA\Mcp\Modules\Files\Office\Xlsx\XlsxCellRef::letters($c) . $r . '"><v>' . $r . '</v></c>';
			}
			$data .= '</row>';
		}
		$path = tempnam(sys_get_temp_dir(), 'xlsxrss');
		file_put_contents($path, XlsxEditFixture::xlsx(['Plan' => ['body' => '<sheetData>' . $data . '</sheetData>']]));
		unset($data);
		try {
			[$used, $result] = $this->probe($path);
		} finally {
			unlink($path);
		}
		self::assertSame('ok', $result, 'the worst sheet within the ceilings is editable');
		self::assertLessThan(self::RSS_BUDGET, $used, sprintf('edit took %.1f MiB of resident memory', $used / 1048576));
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

	/** @param string $path the workbook @return array{0:int,1:string} resident bytes the edit took and its result */
	private function probe(string $path): array {
		$output = [];
		exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=-1 ' . escapeshellarg(__DIR__ . '/xlsx-rss-probe.php') . ' ' . escapeshellarg($path) . ' 2>&1', $output, $status);
		self::assertSame(0, $status, implode("\n", $output));
		[$used, $result] = explode(' ', (string)end($output), 2);
		return [(int)$used, $result];
	}
}
